<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BookIndexer
{
    private const CHUNK_TARGET_CHARS = 2400;

    private const CHUNK_OVERLAP_CHARS = 240;

    private const PAGE_BATCH_SIZE = 8;

    /**
     * Rótulos pedagógicos o pasos de taller repetitivos en libros escolares que no deben abrir sección propia en el índice.
     */
    private const NON_INDEX_CALLOUTS = [
        'aprendo',
        'aprendemos',
        'recuerda',
        'recuerdo',
        'piensa',
        'explora',
        'exploro',
        'reflexiona',
        'reflexiono',
        'aplicacion',
        'planificar',
        'redactar',
        'revisar',
        'publicar',
        'antes de la lectura',
        'durante la lectura',
        'despues de la lectura',
        'prelectura',
        'poslectura',
        'trabaja en equipo',
        'trabajo en equipo',
        'trabajo colaborativo',
        'uso de recursos',
        'mi experiencia',
        'saberes previos',
        'desequilibrio cognitivo',
        'interdisciplinariedad',
        'conectores',
        'glosario',
        'vocabulario',
        'que es',
        'escoge el tema',
        'determina el proposito de la escritura',
        'organiza las ideas',
        'escoge las palabras para decirlo',
        'soy capaz',
        'caja repetida',
    ];

    public function indexPages(int $materialId, array $pages, ?float $deadline = null, ?callable $onReady = null): ?array
    {
        $interpreter = app(PageInterpreter::class);
        $normalized = [];
        foreach ($pages as $i => $page) {
            $number = (int) ($page['page'] ?? $i + 1);
            if ($number < 1 || isset($normalized[$number])) {
                throw new \InvalidArgumentException('Número de página inválido o duplicado');
            }
            $normalized[$number] = [
                'page' => $number,
                'markdown' => trim($page['markdown'] ?? ''),
                'header' => $page['header'] ?? '',
                'footer' => $page['footer'] ?? '',
            ];
        }
        if (! $normalized) {
            throw new \InvalidArgumentException('Sin páginas');
        }
        ksort($normalized);
        $maxPage = array_key_last($normalized);
        $pages = array_values($normalized);
        $revision = hash('sha256', json_encode(['semantic-v1', $interpreter->model, $pages], JSON_THROW_ON_ERROR));
        $cached = DB::table('book_page_analyses')->where('material_id', $materialId)
            ->where('revision', $revision)->pluck('analysis', 'page_number');
        $resolvedAnalyses = [];
        $activeChapterTitle = $activeSectionTitle = null;

        $totalPages = count($pages);
        $i = 0;
        while ($i < $totalPages) {
            $page = $pages[$i];
            $number = $page['page'];
            if (isset($cached[$number])) {
                $analysis = json_decode($cached[$number], true, 512, JSON_THROW_ON_ERROR);
                $resolvedAnalyses[$i] = $analysis;
                foreach ($analysis['segments'] as $segment) {
                    $segAction = $segment['action'];
                    $segTitle = trim((string) ($segment['title'] ?? ''));
                    if ($segAction === 'chapter' && $segTitle !== '') {
                        $activeChapterTitle = $segTitle;
                        $activeSectionTitle = null;
                    } elseif ($segAction === 'section' && $segTitle !== '' && ! $this->isNonIndexCallout($segTitle, 1)) {
                        $activeSectionTitle = $segTitle;
                    }
                }
                $i++;

                continue;
            }

            if ($deadline !== null && microtime(true) >= $deadline) {
                return null;
            }

            // Agrupa hasta PAGE_BATCH_SIZE páginas consecutivas no cacheadas para procesarlas en paralelo
            $batchIndices = [];
            $poolItems = [];
            $emptyAnalyses = [];
            while ($i < $totalPages && count($batchIndices) < self::PAGE_BATCH_SIZE) {
                $p = $pages[$i];
                $pNum = $p['page'];
                if (isset($cached[$pNum])) {
                    break;
                }
                $batchIndices[] = $i;
                if ($p['markdown'] === '') {
                    $emptyAnalyses[$pNum] = ['segments' => [], 'empty' => true];
                } else {
                    $poolItems[] = [
                        'page' => $pNum,
                        'lines' => preg_split('/\R/u', $p['markdown']),
                        'context' => [
                            'chapter' => $activeChapterTitle,
                            'section' => $activeSectionTitle,
                            'header' => $p['header'],
                            'footer' => $p['footer'],
                            'previous' => mb_substr($pages[$i - 1]['markdown'] ?? '', -600),
                            'next' => mb_substr($pages[$i + 1]['markdown'] ?? '', 0, 600),
                        ],
                    ];
                }
                $i++;
            }

            $batchResults = $poolItems !== [] ? $interpreter->interpretBatch($poolItems) : [];
            $rowsToInsert = [];
            foreach ($batchIndices as $idx) {
                $p = $pages[$idx];
                $pNum = $p['page'];
                $analysis = $emptyAnalyses[$pNum] ?? $batchResults[$pNum];
                $resolvedAnalyses[$idx] = $analysis;
                $rowsToInsert[] = [
                    'material_id' => $materialId,
                    'page_number' => $pNum,
                    'revision' => $revision,
                    'markdown' => $p['markdown'],
                    'model' => $interpreter->model,
                    'analysis' => json_encode($analysis + ['header' => $p['header'], 'footer' => $p['footer']], JSON_THROW_ON_ERROR),
                ];
                foreach ($analysis['segments'] as $segment) {
                    $segAction = $segment['action'];
                    $segTitle = trim((string) ($segment['title'] ?? ''));
                    if ($segAction === 'chapter' && $segTitle !== '') {
                        $activeChapterTitle = $segTitle;
                        $activeSectionTitle = null;
                    } elseif ($segAction === 'section' && $segTitle !== '' && ! $this->isNonIndexCallout($segTitle, 1)) {
                        $activeSectionTitle = $segTitle;
                    }
                }
            }
            if ($rowsToInsert !== []) {
                DB::table('book_page_analyses')->insert($rowsToInsert);
            }
        }

        $sectionPageSets = [];
        foreach ($pages as $i => $page) {
            $number = $page['page'];
            foreach ($resolvedAnalyses[$i]['segments'] as $segment) {
                if ($segment['action'] !== 'section') {
                    continue;
                }
                $norm = $this->normalizeSectionKey((string) ($segment['title'] ?? ''));
                if ($norm !== '') {
                    $sectionPageSets[$norm][$number] = true;
                }
            }
        }

        $detected = $parts = [];
        $chapter = $sub = null;

        foreach ($pages as $i => $page) {
            $number = $page['page'];
            $lines = preg_split('/\R/u', $page['markdown']);
            $analysis = $resolvedAnalyses[$i];
            foreach ($analysis['segments'] as $j => $segment) {
                $action = $segment['action'];
                if ($action === 'skip') {
                    continue;
                }
                $end = $analysis['segments'][$j + 1]['start'] ?? count($lines) + 1;
                $text = trim(implode("\n", array_slice($lines, $segment['start'] - 1, $end - $segment['start'])));
                $rawTitle = trim((string) ($segment['title'] ?? ''));
                if ($action === 'section') {
                    $norm = $this->normalizeSectionKey($rawTitle);
                    $pageCount = $norm !== '' ? count($sectionPageSets[$norm] ?? []) : 0;
                    if ($this->isNonIndexCallout($rawTitle, $pageCount)) {
                        $action = 'continue';
                    }
                }
                if ($action === 'chapter' || $action === 'section') {
                    if ($action === 'chapter' && $chapter !== null) {
                        $detected[$chapter]['page_end'] = max($detected[$chapter]['page_end'], $number - 1);
                    }
                    $detected[] = [
                        'level' => $action === 'chapter' ? 1 : 2,
                        'title' => $rawTitle,
                        'page_start' => $number,
                        'page_end' => $number,
                        'char_count' => 0,
                    ];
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

        return DB::transaction(function () use ($materialId, $revision, $detected, $parts, $maxPage): array {
            DB::table('book_page_analyses')->where('material_id', $materialId)->where('revision', '!=', $revision)->delete();
            DB::table('book_page_analyses')->where('material_id', $materialId)->where('revision', $revision)->update(['active' => true]);
            DB::table('book_chunks')->where('material_id', $materialId)->delete();
            DB::table('book_sections')->where('material_id', $materialId)->delete();

            $sectionIdMap = [];
            $lastLevelOneId = null;
            foreach ($detected as $pos => $sec) {
                $parentId = $sec['level'] > 1 ? $lastLevelOneId : null;
                $id = (int) DB::table('book_sections')->insertGetId([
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
                    $chunks[] = $this->formatChunk(
                        $materialId,
                        $sectionId,
                        $number,
                        count($chunks),
                        $detected[$chapter]['title'] ?? null,
                        $detected[$sub]['title'] ?? null,
                        $piece,
                    );
                }
            }
            foreach (array_chunk($chunks, 200) as $batch) {
                DB::table('book_chunks')->insert($batch);
            }

            $images = DB::table('book_images')->where('material_id', $materialId)->get(['id', 'page_number']);
            foreach ($images as $image) {
                $matchedSectionId = $imageSections[(int) $image->page_number] ?? null;
                if ($matchedSectionId !== null) {
                    DB::table('book_images')->where('id', $image->id)->update(['section_id' => $matchedSectionId]);
                }
            }

            DB::table('materials')->where('id', $materialId)->update([
                'page_count' => $maxPage,
                'updated_at' => now(),
            ]);

            return [
                'sections_count' => count($sectionIdMap),
                'chunks_count' => count($chunks),
                'page_count' => $maxPage,
            ];
        });
    }

    /**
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

    /**
     * @return array{sections_count: int, chunks_count: int, page_count: int}
     */
    public function reindexFromStoredChunks(int $materialId): array
    {
        $original = DB::table('book_page_analyses')->where('material_id', $materialId)
            ->where('active', true)->orderBy('page_number')->get()->map(fn ($row) => [
                'page' => $row->page_number,
                'markdown' => $row->markdown,
                'header' => json_decode($row->analysis, true)['header'] ?? '',
                'footer' => json_decode($row->analysis, true)['footer'] ?? '',
            ])->all();
        if ($original) {
            return $this->indexPages($materialId, $original);
        }

        $storedChunks = DB::table('book_chunks')
            ->where('material_id', $materialId)
            ->orderBy('page_number')
            ->orderBy('position')
            ->get(['page_number', 'content']);

        if ($storedChunks->isEmpty()) {
            $fallbackDoc = (string) DB::table('materials')->where('id', $materialId)->value('document');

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

    /**
     * Recupera por SQL (0 tokens) los fragmentos e imágenes de los capítulos o rango de páginas elegidos.
     *
     * @param  list<int>  $sectionIds
     * @return array{
     *     text: string,
     *     chunks: list<object>,
     *     images: list<object>,
     *     sections: list<object>,
     *     page_start: int,
     *     page_end: int,
     *     token_estimate: int
     * }
     */
    public function slice(int $materialId, array $sectionIds = [], ?int $pageStart = null, ?int $pageEnd = null): array
    {
        $selectedSections = collect();
        $cleanIds = array_values(array_filter(array_map('intval', $sectionIds), fn (int $id): bool => $id > 0));

        if ($cleanIds !== []) {
            $selectedSections = DB::table('book_sections')
                ->where('material_id', $materialId)
                ->where(function ($query) use ($cleanIds): void {
                    $query->whereIn('id', $cleanIds)->orWhereIn('parent_id', $cleanIds);
                })
                ->orderBy('position')
                ->get();
        }

        $chunksQuery = DB::table('book_chunks')
            ->where('material_id', $materialId)
            ->orderBy('position');

        if ($cleanIds !== []) {
            $chunksQuery->whereIn('section_id', $selectedSections->pluck('id'));
        }
        if ($pageStart !== null) {
            $chunksQuery->where('page_number', '>=', $pageStart);
        }
        if ($pageEnd !== null) {
            $chunksQuery->where('page_number', '<=', $pageEnd);
        }

        $chunks = $chunksQuery->get()->all();
        if ($chunks === []) {
            $fallbackDoc = '';
            if (! $cleanIds && ! $pageStart && ! $pageEnd && ! $this->hasAnalysis($materialId)) {
                $fallbackDoc = (string) DB::table('materials')->where('id', $materialId)->value('document');
            }

            return [
                'text' => $fallbackDoc,
                'chunks' => [],
                'images' => [],
                'sections' => $selectedSections->all(),
                'page_start' => $pageStart ?? 1,
                'page_end' => $pageEnd ?? 1,
                'token_estimate' => max(0, (int) ceil(mb_strlen($fallbackDoc) / 4)),
            ];
        }

        $chunkPages = array_values(array_unique(array_map(fn (object $c): int => (int) $c->page_number, $chunks)));
        $resolvedStart = $pageStart ?? min($chunkPages);
        $resolvedEnd = $pageEnd ?? max($chunkPages);

        $images = DB::table('book_images')
            ->where('material_id', $materialId)
            ->whereIn('page_number', $chunkPages)
            ->orderBy('page_number')
            ->orderBy('id')
            ->get()
            ->all();

        if ($selectedSections->isEmpty()) {
            $selectedSections = DB::table('book_sections')
                ->where('material_id', $materialId)
                ->where('page_end', '>=', $resolvedStart)
                ->where('page_start', '<=', $resolvedEnd)
                ->orderBy('position')
                ->get()
                ->values();
        }

        $formattedBlocks = [];
        $tokenSum = 0;
        foreach ($chunks as $chunk) {
            $header = $chunk->heading_path ? " [{$chunk->heading_path}]" : '';
            $formattedBlocks[] = "[Página {$chunk->page_number}{$header}]\n{$chunk->content}";
            $tokenSum += (int) $chunk->token_estimate;
        }

        return [
            'text' => implode("\n\n", $formattedBlocks),
            'chunks' => $chunks,
            'images' => $images,
            'sections' => $selectedSections->all(),
            'page_start' => $resolvedStart,
            'page_end' => $resolvedEnd,
            'token_estimate' => $tokenSum,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function sectionOptions(int $materialId): array
    {
        $options = [];
        foreach (DB::table('book_sections')->where('material_id', $materialId)->orderBy('position')->get() as $row) {
            $prefix = $row->parent_id ? '↳ ' : '';
            $pages = $row->page_start === $row->page_end
                ? "pág. {$row->page_start}"
                : "págs. {$row->page_start}–{$row->page_end}";
            $options[(int) $row->id] = "{$prefix}{$row->title} ({$pages} · ~{$row->token_estimate} tok)";
        }

        return $options;
    }

    public function hasAnalysis(int $materialId): bool
    {
        return DB::table('book_page_analyses')->where('material_id', $materialId)->where('active', true)->exists();
    }

    private function normalizeSectionKey(string $title): string
    {
        $ascii = Str::lower(Str::ascii($title));
        $clean = preg_replace('/[^a-z0-9\s]+/', ' ', $ascii) ?? $ascii;
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? trim($clean);

        return $clean;
    }

    private function isNonIndexCallout(string $title, int $distinctPages): bool
    {
        $norm = $this->normalizeSectionKey($title);
        if ($norm === '') {
            return true;
        }
        if ($distinctPages >= 3) {
            return true;
        }
        if (str_starts_with($norm, 'competencia ')) {
            return true;
        }

        return in_array($norm, self::NON_INDEX_CALLOUTS, true);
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

    private function chunkText(string $text): iterable
    {
        $buffer = '';
        foreach ($this->splitMarkdownBlocks($text) as $block) {
            $pieces = mb_strlen($block) > self::CHUNK_TARGET_CHARS
                ? $this->splitBySentences($block, self::CHUNK_TARGET_CHARS) : [$block];
            foreach ($pieces as $piece) {
                if ($buffer !== '' && mb_strlen($buffer) + mb_strlen($piece) + 2 > self::CHUNK_TARGET_CHARS) {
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
