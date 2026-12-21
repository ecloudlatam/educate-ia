<?php

namespace Ingestion;

use Illuminate\Database\ConnectionInterface;

class BookIndexer
{
    public function __construct(private ConnectionInterface $db, private PageInterpreter $interpreter) {}

    private const CHUNK_TARGET_CHARS = 2400;
    private const CHUNK_OVERLAP_CHARS = 240;

    // null means that the next scheduled poll will resume from the last validated page.
    public function indexPages(int $materialId, array $pages, ?float $deadline = null, ?callable $onReady = null): ?array
    {
        $normalized = [];
        foreach ($pages as $i => $page) {
            $number = (int) ($page['page'] ?? $i + 1);
            if ($number < 1 || isset($normalized[$number])) {
                throw new \InvalidArgumentException('Número de página inválido o duplicado');
            }
            $normalized[$number] = ['page' => $number, 'markdown' => trim($page['markdown'] ?? ''),
                'header' => $page['header'] ?? '', 'footer' => $page['footer'] ?? ''];
        }
        if (!$normalized) {
            throw new \InvalidArgumentException('Sin páginas');
        }
        ksort($normalized);
        $maxPage = array_key_last($normalized);
        $pages = array_values($normalized);
        $revision = hash('sha256', json_encode(['semantic-v1', $this->interpreter->model, $pages], JSON_THROW_ON_ERROR));
        $cached = $this->db->table('book_page_analyses')->where('material_id', $materialId)
            ->where('revision', $revision)->pluck('analysis', 'page_number');
        $detected = $parts = [];
        $chapter = $sub = null;
        foreach ($pages as $i => $page) {
            $number = $page['page'];
            $lines = preg_split('/\R/u', $page['markdown']);
            if (isset($cached[$number])) {
                $analysis = json_decode($cached[$number], true, 512, JSON_THROW_ON_ERROR);
            } else {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return null;
                }
                $context = [
                    'chapter' => $detected[$chapter]['title'] ?? null,
                    'section' => $detected[$sub]['title'] ?? null,
                    'header' => $page['header'], 'footer' => $page['footer'],
                    'previous' => mb_substr($pages[$i-1]['markdown'] ?? '', -600),
                    'next' => mb_substr($pages[$i+1]['markdown'] ?? '', 0, 600),
                ];
                $analysis = $page['markdown'] === '' ? ['segments' => [], 'empty' => true]
                    : $this->interpreter->interpret($number, $lines, $context);
                $this->db->table('book_page_analyses')->insert([
                    'material_id' => $materialId, 'page_number' => $number, 'revision' => $revision,
                    'markdown' => $page['markdown'], 'model' => $this->interpreter->model,
                    'analysis' => json_encode($analysis + ['header' => $page['header'], 'footer' => $page['footer']], JSON_THROW_ON_ERROR),
                ]);
            }
            foreach ($analysis['segments'] as $j => $segment) {
                $action = $segment['action'];
                if ($action === 'skip') {
                    continue;
                }
                $end = $analysis['segments'][$j+1]['start'] ?? count($lines)+1;
                $text = trim(implode("\n", array_slice($lines, $segment['start']-1, $end-$segment['start'])));
                if ($action === 'chapter' || $action === 'section') {
                    if ($action === 'chapter' && $chapter !== null) {
                        $detected[$chapter]['page_end'] = max($detected[$chapter]['page_end'], $number-1);
                    }
                    $detected[] = ['level' => $action === 'chapter' ? 1 : 2, 'title' => trim($segment['title']),
                        'page_start' => $number, 'page_end' => $number, 'char_count' => 0];
                    if ($action === 'chapter') {
                        $chapter = array_key_last($detected);
                        $sub = null;
                    } else {
                        $sub = array_key_last($detected);
                    }
                }
                foreach ([$chapter, $sub] as $pos) {
                    if ($pos !== null) {
                        $detected[$pos]['page_end'] = $number;
                        $detected[$pos]['char_count'] += mb_strlen($text);
                    }
                }
                if ($text !== '') {
                    $parts[] = [$number, $chapter, $sub, $text];
                }
            }
        }

        if ($onReady) {
            $onReady();
        }

        return $this->db->transaction(function () use ($materialId, $revision, $detected, $parts, $maxPage): array {
            $this->db->table('book_page_analyses')->where('material_id', $materialId)->where('revision', '!=', $revision)->delete();
            $this->db->table('book_page_analyses')->where('material_id', $materialId)->where('revision', $revision)->update(['active' => true]);
            $this->db->table('book_chunks')->where('material_id', $materialId)->delete();
            $this->db->table('book_sections')->where('material_id', $materialId)->delete();

            $sectionIdMap = [];
            $lastLevelOneId = null;
            foreach ($detected as $pos => $sec) {
                $parentId = $sec['level'] > 1 ? $lastLevelOneId : null;
                $id = (int) $this->db->table('book_sections')->insertGetId([
                    'material_id' => $materialId,
                    'parent_id' => $parentId,
                    'position' => $pos,
                    'level' => $sec['level'],
                    'title' => mb_substr($sec['title'], 0, 250),
                    'page_start' => $sec['page_start'],
                    'page_end' => $sec['page_end'],
                    'char_count' => $sec['char_count'],
                    'token_estimate' => max(1, (int) ceil($sec['char_count'] / 4)),
                ]);
                if ($sec['level'] === 1) {
                    $lastLevelOneId = $id;
                }
                $sectionIdMap[$pos] = $id;
            }

            $chunks = [];
            $imageSections = [];
            foreach ($parts as [$number, $chapter, $sub, $text]) {
                $sectionId = $sectionIdMap[$sub ?? $chapter] ?? null;
                $imageSections[$number] ??= $sectionId;
                foreach ($this->chunkText($text) as $piece) {
                    $chunks[] = $this->formatChunk($materialId, $sectionId, $number, count($chunks),
                        $detected[$chapter]['title'] ?? null, $detected[$sub]['title'] ?? null, $piece);
                }
            }
            foreach (array_chunk($chunks, 200) as $batch) {
                $this->db->table('book_chunks')->insert($batch);
            }

            $images = $this->db->table('book_images')->where('material_id', $materialId)->get(['id', 'page_number']);
            foreach ($images as $image) {
                $matchedSectionId = $imageSections[(int) $image->page_number] ?? null;
                if ($matchedSectionId !== null) {
                    $this->db->table('book_images')->where('id', $image->id)->update(['section_id' => $matchedSectionId]);
                }
            }

            $this->db->table('materials')->where('id', $materialId)->update([
                'page_count' => $maxPage,
                'updated_at' => new \DateTimeImmutable(),
            ]);

            return [
                'sections_count' => count($sectionIdMap),
                'chunks_count' => count($chunks),
                'page_count' => $maxPage,
            ];
        });
    }

    /**
     * Reconstruye las secciones e índice limpio desde los `book_chunks` ya almacenados (sin repetir LlamaParse).
     *
     * @return array{sections_count: int, chunks_count: int, page_count: int}
     */
    public function reindexFromStoredChunks(int $materialId): array
    {
        $original = $this->db->table('book_page_analyses')->where('material_id', $materialId)
            ->where('active', true)->orderBy('page_number')->get()->map(fn ($row) => [
                'page' => $row->page_number, 'markdown' => $row->markdown,
                'header' => json_decode($row->analysis, true)['header'] ?? '',
                'footer' => json_decode($row->analysis, true)['footer'] ?? '',
            ])->all();
        if ($original) {
            return $this->indexPages($materialId, $original);
        }

        $storedChunks = $this->db->table('book_chunks')
            ->where('material_id', $materialId)
            ->orderBy('page_number')
            ->orderBy('position')
            ->get(['page_number', 'content']);

        if ($storedChunks->isEmpty()) {
            $fallbackDoc = (string) $this->db->table('materials')->where('id', $materialId)->value('document');

            return $this->indexPlainText($materialId, $fallbackDoc);
        }

        $pagesByNum = [];
        $previousChunkText = '';
        foreach ($storedChunks as $chunk) {
            $pageNum = max(1, (int) $chunk->page_number);
            $raw = trim((string) $chunk->content);
            if ($raw === '') {
                continue;
            }
            $deduped = $this->stripLeadingOverlap($previousChunkText, $raw);
            $previousChunkText = $raw;
            if ($deduped === '') {
                continue;
            }
            $pagesByNum[$pageNum] = isset($pagesByNum[$pageNum])
                ? $pagesByNum[$pageNum]."\n\n".$deduped
                : $deduped;
        }

        if ($pagesByNum === []) {
            return ['sections_count' => 0, 'chunks_count' => 0, 'page_count' => 0];
        }

        ksort($pagesByNum);
        $pages = [];
        foreach ($pagesByNum as $pageNum => $markdown) {
            $pages[] = ['page' => (int) $pageNum, 'markdown' => $markdown];
        }

        return $this->indexPages($materialId, $pages);
    }

    private function stripLeadingOverlap(string $previous, string $current): string
    {
        if ($previous === '' || $current === '') {
            return $current;
        }

        $tail = mb_substr($previous, -320);
        $maxCheck = min(mb_strlen($tail), mb_strlen($current));
        for ($len = $maxCheck; $len >= 24; $len--) {
            $candidate = mb_substr($tail, -$len);
            if (str_starts_with($current, $candidate)) {
                return ltrim(mb_substr($current, $len));
            }
        }

        return $current;
    }

    /**
     * Indexa texto plano (ej. archivo TXT) dividiéndolo en páginas virtuales de ~3 000 caracteres.
     *
     * @return array{sections_count: int, chunks_count: int, page_count: int}
     */
    public function indexPlainText(int $materialId, string $text): array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return ['sections_count' => 0, 'chunks_count' => 0, 'page_count' => 0];
        }

        $paragraphs = preg_split('/\R{2,}/u', $trimmed) ?: [$trimmed];
        $pages = [];
        $buffer = '';
        $pageNum = 1;

        foreach ($paragraphs as $paragraph) {
            $candidate = $buffer === '' ? $paragraph : $buffer."\n\n".$paragraph;
            if ($buffer !== '' && mb_strlen($candidate) > 3000) {
                $pages[] = ['page' => $pageNum++, 'markdown' => $buffer];
                $buffer = $paragraph;
            } else {
                $buffer = $candidate;
            }
        }
        if ($buffer !== '') {
            $pages[] = ['page' => $pageNum, 'markdown' => $buffer];
        }

        return $this->indexPages($materialId, $pages);
    }

    private function chunkText(string $text): iterable
    {
        $buffer = '';
        foreach ($this->splitMarkdownBlocks($text) as $block) {
            $pieces = mb_strlen($block) > self::CHUNK_TARGET_CHARS
                ? $this->splitBySentences($block, self::CHUNK_TARGET_CHARS) : [$block];
            foreach ($pieces as $piece) {
                if ($buffer !== '' && mb_strlen($buffer)+mb_strlen($piece)+2 > self::CHUNK_TARGET_CHARS) {
                    yield $buffer;
                    $buffer = $this->tailOverlap($buffer);
                }
                $buffer = trim($buffer."\n\n".$piece);
            }
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }

    private function formatChunk(?int $materialId, ?int $sectionId, int $pageNumber, int $position, ?string $chapter, ?string $sub, string $text): array
    {
        $clean = trim($text);
        $path = implode(' › ', array_filter([$chapter, $sub]));

        return [
            'material_id' => $materialId,
            'section_id' => $sectionId,
            'page_number' => $pageNumber,
            'position' => $position,
            'heading_path' => $path !== '' ? mb_substr($path, 0, 500) : null,
            'content' => $clean,
            'token_estimate' => max(1, (int) ceil(mb_strlen($clean) / 4)),
        ];
    }

    /**
     * Separa párrafos conservando tablas Markdown intactas.
     *
     * @return list<string>
     */
    private function splitMarkdownBlocks(string $markdown): array
    {
        $lines = preg_split('/\R/u', $markdown) ?: [];
        $blocks = [];
        $current = [];
        $inTable = false;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            $isTableLine = str_starts_with($trimmed, '|');

            if ($isTableLine) {
                if (! $inTable && $current !== []) {
                    $blocks[] = implode("\n", $current);
                    $current = [];
                }
                $inTable = true;
                $current[] = $line;

                continue;
            }

            if ($inTable) {
                $blocks[] = implode("\n", $current);
                $current = [];
                $inTable = false;
            }

            if ($trimmed === '') {
                if ($current !== []) {
                    $blocks[] = implode("\n", $current);
                    $current = [];
                }

                continue;
            }

            $current[] = $line;
        }

        if ($current !== []) {
            $blocks[] = implode("\n", $current);
        }

        return array_values(array_filter(array_map('trim', $blocks), fn (string $b): bool => $b !== ''));
    }

    /**
     * @return list<string>
     */
    private function splitBySentences(string $text, int $maxChars): array
    {
        if (str_starts_with(trim($text), '|')) {
            return [$text];
        }

        $sentences = preg_split('/(?<=[.!?])\s+/u', $text) ?: [$text];
        $pieces = [];
        $current = '';

        foreach ($sentences as $sentence) {
            if (mb_strlen($sentence) > $maxChars) {
                if ($current !== '') {
                    $pieces[] = $current;
                    $current = '';
                }
                foreach (mb_str_split($sentence, $maxChars) as $part) {
                    $pieces[] = $part;
                }

                continue;
            }

            $candidate = $current === '' ? $sentence : $current.' '.$sentence;
            if ($current !== '' && mb_strlen($candidate) > $maxChars) {
                $pieces[] = $current;
                $current = $sentence;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }

    private function tailOverlap(string $text): string
    {
        $clean = trim($text);
        if (mb_strlen($clean) <= self::CHUNK_OVERLAP_CHARS || str_starts_with($clean, '|')) {
            return '';
        }

        $tail = mb_substr($clean, -self::CHUNK_OVERLAP_CHARS);
        $spacePos = mb_strpos($tail, ' ');

        return $spacePos !== false ? trim(mb_substr($tail, $spacePos + 1)) : trim($tail);
    }

}
