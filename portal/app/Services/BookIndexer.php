<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class BookIndexer
{
    private const CHUNK_TARGET_CHARS = 2400;

    private const CHUNK_OVERLAP_CHARS = 240;

    private const FALLBACK_PAGES_PER_SECTION = 20;

    /**
     * Construye el índice jerárquico de capítulos/páginas (PageIndex) y fragmentos lógicos con solapamiento (0 tokens).
     *
     * @param  list<array{page: int, markdown: string}>  $pages
     * @return array{sections_count: int, chunks_count: int, page_count: int}
     */
    public function indexPages(int $materialId, array $pages): array
    {
        $normalized = [];
        foreach ($pages as $idx => $entry) {
            $pageNumber = max(1, (int) ($entry['page'] ?? ($idx + 1)));
            $markdown = trim((string) ($entry['markdown'] ?? ''));
            $normalized[] = ['page' => $pageNumber, 'markdown' => $markdown];
        }

        if ($normalized === []) {
            return ['sections_count' => 0, 'chunks_count' => 0, 'page_count' => 0];
        }

        usort($normalized, fn (array $a, array $b): int => $a['page'] <=> $b['page']);
        $maxPage = max(array_column($normalized, 'page'));

        return DB::transaction(function () use ($materialId, $normalized, $maxPage): array {
            DB::table('book_chunks')->where('material_id', $materialId)->delete();
            DB::table('book_sections')->where('material_id', $materialId)->delete();

            $detected = $this->extractSections($normalized);
            if ($detected === []) {
                $detected = $this->fallbackPageSections($normalized);
            }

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

            $chunks = $this->buildChunks($normalized, $detected, $sectionIdMap);
            foreach (array_chunk($chunks, 200) as $batch) {
                DB::table('book_chunks')->insert($batch);
            }

            $images = DB::table('book_images')->where('material_id', $materialId)->get(['id', 'page_number']);
            foreach ($images as $image) {
                $matchedSectionId = $this->resolveSectionForPage((int) $image->page_number, $detected, $sectionIdMap);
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
     * Reconstruye las secciones e índice limpio desde los `book_chunks` ya almacenados (0 créditos LlamaParse, 0 tokens).
     *
     * @return array{sections_count: int, chunks_count: int, page_count: int}
     */
    public function reindexFromStoredChunks(int $materialId): array
    {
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

        if ($selectedSections->isNotEmpty() && $pageStart === null && $pageEnd === null) {
            $ids = $selectedSections->pluck('id')->all();
            $minPage = (int) $selectedSections->min('page_start');
            $maxPage = (int) $selectedSections->max('page_end');
            $chunksQuery->where(function ($q) use ($ids, $minPage, $maxPage): void {
                $q->whereIn('section_id', $ids)
                    ->orWhereBetween('page_number', [$minPage, $maxPage]);
            });
        } else {
            if ($pageStart !== null && $pageStart > 0) {
                $chunksQuery->where('page_number', '>=', $pageStart);
            }
            if ($pageEnd !== null && $pageEnd > 0) {
                $chunksQuery->where('page_number', '<=', $pageEnd);
            }
        }

        $chunks = $chunksQuery->get()->all();
        if ($chunks === []) {
            $fallbackDoc = (string) DB::table('materials')->where('id', $materialId)->value('document');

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

        $filteredChunks = array_values(array_filter(
            $chunks,
            fn (object $chunk): bool => ! $this->isEditorialChunk($chunk)
        ));
        if ($filteredChunks !== []) {
            $chunks = $filteredChunks;
        }

        if ($cleanIds === [] && $pageStart === null && $pageEnd === null) {
            $firstUnitPage = $this->firstMajorUnitPageFromDb($materialId);
            if ($firstUnitPage !== null) {
                $afterFrontMatter = array_values(array_filter(
                    $chunks,
                    fn (object $chunk): bool => (int) $chunk->page_number >= $firstUnitPage
                ));
                if ($afterFrontMatter !== []) {
                    $chunks = $afterFrontMatter;
                }
            }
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

        if ($images === []) {
            $images = DB::table('book_images')
                ->where('material_id', $materialId)
                ->whereBetween('page_number', [$resolvedStart, $resolvedEnd])
                ->orderBy('page_number')
                ->orderBy('id')
                ->get()
                ->all();
        }

        if ($selectedSections->isEmpty()) {
            $selectedSections = DB::table('book_sections')
                ->where('material_id', $materialId)
                ->where('page_end', '>=', $resolvedStart)
                ->where('page_start', '<=', $resolvedEnd)
                ->orderBy('position')
                ->get()
                ->reject(fn (object $s): bool => $this->isEditorialHeading((string) $s->title))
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
        $rows = DB::table('book_sections')
            ->where('material_id', $materialId)
            ->orderBy('position')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $subFreq = [];
        $firstMajorUnitPage = null;
        $childTokenSums = [];
        $currentParentId = null;

        foreach ($rows as $row) {
            $clean = $this->cleanHeadingTitle((string) $row->title);
            $norm = mb_strtolower($clean);
            if ((int) $row->level > 1 && $norm !== '') {
                $subFreq[$norm] = ($subFreq[$norm] ?? 0) + 1;
                if ($currentParentId !== null) {
                    $childTokenSums[$currentParentId] = ($childTokenSums[$currentParentId] ?? 0) + (int) $row->token_estimate;
                }
            } else {
                $currentParentId = (int) $row->id;
                if (
                    $firstMajorUnitPage === null
                    && (int) $row->page_start > 1
                    && (int) $row->page_start <= 35
                    && $this->isFirstMajorUnitTitle($clean)
                ) {
                    $firstMajorUnitPage = (int) $row->page_start;
                }
            }
        }

        $options = [];
        foreach ($rows as $row) {
            $clean = $this->cleanHeadingTitle((string) $row->title);
            $norm = mb_strtolower($clean);
            $isSub = (int) $row->level > 1;

            if ($rows->count() > 1) {
                if ($firstMajorUnitPage !== null && (int) $row->page_start < $firstMajorUnitPage) {
                    continue;
                }
                if ($this->isNoiseHeading($clean)) {
                    continue;
                }
                if ($isSub && (($subFreq[$norm] ?? 0) >= 3 || (int) $row->token_estimate < 30)) {
                    continue;
                }
            }

            $prefix = $isSub ? '↳ ' : '';
            $pages = $row->page_start === $row->page_end
                ? "pág. {$row->page_start}"
                : "págs. {$row->page_start}–{$row->page_end}";
            $tokens = (int) $row->token_estimate;
            if (! $isSub && (int) $row->page_end > (int) $row->page_start && $tokens < 200 && isset($childTokenSums[(int) $row->id])) {
                $tokens += $childTokenSums[(int) $row->id];
            }
            $label = $clean !== '' ? $clean : (string) $row->title;
            $options[(int) $row->id] = "{$prefix}{$label} ({$pages} · ~{$tokens} tok)";
        }

        if ($options === []) {
            foreach ($rows as $row) {
                $clean = $this->cleanHeadingTitle((string) $row->title) ?: (string) $row->title;
                $prefix = $row->level > 1 ? '↳ ' : '';
                $pages = $row->page_start === $row->page_end
                    ? "pág. {$row->page_start}"
                    : "págs. {$row->page_start}–{$row->page_end}";
                $options[(int) $row->id] = "{$prefix}{$clean} ({$pages} · ~{$row->token_estimate} tok)";
            }
        }

        return $options;
    }

    private function firstMajorUnitPageFromDb(int $materialId): ?int
    {
        $rows = DB::table('book_sections')
            ->where('material_id', $materialId)
            ->where('level', 1)
            ->where('page_start', '>', 1)
            ->where('page_start', '<=', 35)
            ->orderBy('position')
            ->get(['title', 'page_start']);

        foreach ($rows as $row) {
            if ($this->isFirstMajorUnitTitle($this->cleanHeadingTitle((string) $row->title))) {
                return (int) $row->page_start;
            }
        }

        return null;
    }

    private function isFirstMajorUnitTitle(string $title): bool
    {
        return (bool) preg_match('/^(?:unidad|cap[íi]tulo|m[óo]dulo|parte)\s+(?:1|I)\b/iu', trim($title));
    }

    /**
     * @param  list<array{page: int, markdown: string}>  $pages
     * @return list<array{title: string, level: int, page_start: int, page_end: int, char_count: int}>
     */
    private function extractSections(array $pages): array
    {
        // Paso 1: detectar subtítulos repetitivos (>= 3 veces) y el arranque de la Unidad/Capítulo 1
        $subHeadingCounts = [];
        $firstMajorUnitPage = null;

        foreach ($pages as $entry) {
            $pageNum = $entry['page'];
            $lines = preg_split('/\R/u', $entry['markdown']) ?: [];
            foreach ($lines as $rawLine) {
                $trimmed = trim($rawLine);
                if ($trimmed === '') {
                    continue;
                }
                $heading = $this->detectHeading($trimmed);
                if ($heading === null) {
                    continue;
                }
                if ($heading['level'] > 1) {
                    $norm = mb_strtolower($heading['title']);
                    $subHeadingCounts[$norm] = ($subHeadingCounts[$norm] ?? 0) + 1;
                } elseif (
                    $firstMajorUnitPage === null
                    && $pageNum > 1
                    && $pageNum <= 35
                    && $this->isFirstMajorUnitTitle($heading['title'])
                ) {
                    $firstMajorUnitPage = $pageNum;
                }
            }
        }

        $repeatedSubheadings = array_keys(array_filter($subHeadingCounts, fn (int $count): bool => $count >= 3));
        $repeatedLookup = array_flip($repeatedSubheadings);

        // Paso 2: construir secciones limpias ignorando preliminares previos a Unidad 1 y cajitas repetitivas
        $sections = [];
        $currentIdx = null;
        $maxPage = end($pages)['page'];

        foreach ($pages as $entry) {
            $pageNum = $entry['page'];
            $lines = preg_split('/\R/u', $entry['markdown']) ?: [];
            foreach ($lines as $rawLine) {
                $trimmed = trim($rawLine);
                if ($trimmed === '') {
                    continue;
                }

                $heading = $this->detectHeading($trimmed);
                $acceptHeading = $heading !== null
                    && ! ($firstMajorUnitPage !== null && $pageNum < $firstMajorUnitPage)
                    && ! ($heading['level'] > 1 && isset($repeatedLookup[mb_strtolower($heading['title'])]));

                if ($acceptHeading) {
                    $sections[] = [
                        'title' => $heading['title'],
                        'level' => $heading['level'],
                        'page_start' => $pageNum,
                        'page_end' => $pageNum,
                        'char_count' => 0,
                    ];
                    $currentIdx = count($sections) - 1;

                    continue;
                }

                if ($currentIdx === null) {
                    $sections[] = [
                        'title' => 'Introducción / Preliminares',
                        'level' => 1,
                        'page_start' => $pageNum,
                        'page_end' => $pageNum,
                        'char_count' => 0,
                    ];
                    $currentIdx = 0;
                }

                $sections[$currentIdx]['char_count'] += mb_strlen($trimmed) + 1;
                $sections[$currentIdx]['page_end'] = $pageNum;
            }
        }

        if (count($sections) === 1 && $sections[0]['title'] === 'Introducción / Preliminares') {
            return [];
        }

        // Paso 3: absorber micro-subtítulos de ruido (< 120 chars / ~30 tok) en su sección contenedora
        $merged = [];
        foreach ($sections as $sec) {
            if ($sec['level'] > 1 && $sec['char_count'] < 120 && $merged !== []) {
                $lastIdx = count($merged) - 1;
                $merged[$lastIdx]['char_count'] += $sec['char_count'];
                $merged[$lastIdx]['page_end'] = max($merged[$lastIdx]['page_end'], $sec['page_end']);

                continue;
            }
            $merged[] = $sec;
        }
        $sections = $merged;

        // Paso 4: propagar page_end y sumar char_count real de los subtemas al capítulo/unidad padre (level 1)
        $total = count($sections);
        for ($i = 0; $i < $total; $i++) {
            if ($sections[$i]['level'] === 1) {
                $end = $sections[$i]['page_end'];
                $totalChars = $sections[$i]['char_count'];
                $foundNextLevelOne = false;
                for ($j = $i + 1; $j < $total; $j++) {
                    if ($sections[$j]['level'] === 1) {
                        $foundNextLevelOne = true;
                        $beforeNext = max($sections[$i]['page_start'], $sections[$j]['page_start'] - 1);
                        $end = max($end, $beforeNext);
                        break;
                    }
                    $end = max($end, $sections[$j]['page_end']);
                    $totalChars += $sections[$j]['char_count'];
                }
                if (! $foundNextLevelOne) {
                    $end = max($end, $maxPage);
                }
                $sections[$i]['page_end'] = min($maxPage, max($sections[$i]['page_start'], $end));
                $sections[$i]['char_count'] = $totalChars;
            }
        }

        return array_values(array_filter($sections, fn (array $s): bool => $s['char_count'] > 0 || $total <= 50));
    }

    public function cleanHeadingTitle(string $raw): string
    {
        $clean = str_replace(['**', '__', '`'], '', $raw);
        $clean = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0E}\x{FE0F}\x{200D}]+/u', '', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean, " \t\n\r\0\x0B*#•·-–—");
    }

    /**
     * @return array{title: string, level: int}|null
     */
    private function detectHeading(string $line): ?array
    {
        if (str_starts_with($line, '|')) {
            return null;
        }

        if (preg_match('/^(#{1,3})\s+(.{1,180})$/u', $line, $m)) {
            $hashes = strlen($m[1]);
            $cleanTitle = $this->cleanHeadingTitle($m[2]);
            if (
                $cleanTitle === ''
                || preg_match('/^[-:=]+$/', $cleanTitle)
                || $this->looksLikeTocEntry($cleanTitle)
                || $this->isNoiseHeading($cleanTitle)
            ) {
                return null;
            }

            $isChapter = (bool) preg_match('/^(?:cap[íi]tulo|unidad|m[óo]dulo|parte|bloque|tema)\b/iu', $cleanTitle);

            return [
                'title' => $cleanTitle,
                'level' => $isChapter ? 1 : min(2, $hashes),
            ];
        }

        if (preg_match('/^\*{0,2}((?:cap[íi]tulo|unidad|m[óo]dulo|parte)\s+(?:[IVXLCDM]+|\d+)[:.\-\s]*[^\n]{0,140})\*{0,2}$/iu', $line, $m)) {
            $cleanTitle = $this->cleanHeadingTitle($m[1]);
            if ($cleanTitle === '' || $this->looksLikeTocEntry($cleanTitle) || $this->isNoiseHeading($cleanTitle)) {
                return null;
            }

            return [
                'title' => $cleanTitle,
                'level' => 1,
            ];
        }

        return null;
    }

    private function looksLikeTocEntry(string $title): bool
    {
        return (bool) preg_match('/(?:\.{3,}\s*\d+\s*$|\s{2,}\d{1,4}\s*$)/u', $title);
    }

    public function isNoiseHeading(string $title): bool
    {
        $clean = $this->cleanHeadingTitle($title);
        if (mb_strlen($clean) < 3) {
            return true;
        }

        // Números sueltos o números romanos aislados (ej. "6", "12", "II")
        if (preg_match('/^(?:\d+|[IVXLCDM]+)$/iu', $clean)) {
            return true;
        }

        // Códigos curriculares de destrezas (ej. LL.3.1.1., M.4.1.2., CN.3.2.1., CS.3.1.1., ECA.3.1.1.)
        if (preg_match('/^[A-ZÁÉÍÓÚ]{1,4}\.\d+(?:\.\d+){1,4}\.?$/u', $clean)) {
            return true;
        }

        if ($this->isEditorialHeading($clean)) {
            return true;
        }

        // Cajitas e insignias didácticas repetitivas en textos escolares
        return (bool) preg_match(
            '/^(?:mi\s+experiencia|me\s+gusta\s+pensar|aprendo|aplico|practico|exploro|reflexiono|comprendo|conozco|recuerdo|¿?sab[íi]as\s+qu[ée]\??|glosario|tic|trabajo\s+(?:colaborativo|en\s+equipo)|interdisciplinariedad|competencia\s+(?:socioemocional|matem[áa]tica|comunicacional|digital|ciudadana)|evaluaci[óo]n\s+(?:formativa|sumativa|diagn[óo]stica)|autoevaluaci[óo]n|coevaluaci[óo]n|heteroevaluaci[óo]n|para\s+recordar|dato\s+curioso|curiosidades|vocabulario|actividades?|ejercicios?|taller)$/iu',
            mb_strtolower($clean)
        );
    }

    public function isEditorialHeading(string $title): bool
    {
        $normalized = mb_strtolower($this->cleanHeadingTitle($title));
        if ($normalized === '') {
            return false;
        }

        if (preg_match('/(?:maya\s+ediciones|portafolio\s+mentor|libro\s+resuelto|secciones\s+flotantes|conoce\s+tu\s+libro|p[áa]gina\s+de\s+entrada\s+de\s+bloque|derechos\s+reservados|\bisbn\b)/iu', $normalized)) {
            return true;
        }

        return (bool) preg_match(
            '/^(?:introducci[óo]n\s*\/\s*preliminares|preliminares|portada|contraportada|cr[ée]ditos?|copyright|ficha\s+t[ée]cnica|equipo\s+editorial|presentaci[óo]n(?:\s+editorial)?|pr[óo]logo|prefacio|[íi]ndice(?:\s+general|\s+de\s+contenidos?)?|tabla\s+de\s+contenidos?|contenidos?|sumario|c[óo]mo\s+(?:es|usar)\s+(?:este|tu)\s+libro|estructura\s+del\s+(?:libro|texto)|organizaci[óo]n\s+del\s+(?:libro|texto)|apertura\s+de\s+unidad|evaluaci[óo]n\s+diagn[óo]stica|bibliograf[íi]a|referencias\s+bibliogr[áa]ficas)$/iu',
            $normalized
        );
    }

    public function isEditorialChunk(object $chunk): bool
    {
        $headingPath = trim((string) ($chunk->heading_path ?? ''));
        if ($headingPath !== '') {
            foreach (explode(' > ', $headingPath) as $segment) {
                if ($this->isEditorialHeading($segment)) {
                    return true;
                }
            }
        }

        $content = (string) ($chunk->content ?? '');
        if ($content === '') {
            return true;
        }

        // Señales inequívocas de páginas editoriales, derechos de autor o guía "Conoce tu libro"
        $editorialMarkers = [
            '/\bISBN\b/i',
            '/derechos\s+reservados/iu',
            '/prohibida\s+(?:la|su)\s+reproducci[óo]n/iu',
            '/portafolio\s+mentor/iu',
            '/conoce\s+tu\s+libro/iu',
            '/c[óo]mo\s+(?:es|usar)\s+(?:este|tu)\s+libro/iu',
            '/p[áa]gina\s+de\s+entrada\s+de\s+bloque/iu',
            '/libros\s+de\s+texto\s+oficiales\s+con\s+respuestas/iu',
            '/soporte\s+t[ée]cnico\s+permanente\s+y\s+chatbot/iu',
            '/estructura\s+del\s+(?:libro|texto)\s+escolar/iu',
            '/maya\s+ediciones/iu',
        ];
        foreach ($editorialMarkers as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        // Detecta páginas de tabla de contenidos (múltiples líneas terminando en número de página)
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/u', $content) ?: []),
            fn (string $l): bool => $l !== ''
        ));
        if (count($lines) >= 5) {
            $tocLines = 0;
            foreach ($lines as $line) {
                if (preg_match('/(?:\.{3,}\s*\d{1,4}\s*$|^(?:unidad|cap[íi]tulo|bloque|m[óo]dulo|tema)\b.+\s+\d{1,4}\s*$)/iu', $line)) {
                    $tocLines++;
                }
            }
            if ($tocLines >= 4 && ($tocLines / count($lines)) >= 0.4) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{page: int, markdown: string}>  $pages
     * @return list<array{title: string, level: int, page_start: int, page_end: int, char_count: int}>
     */
    private function fallbackPageSections(array $pages): array
    {
        $groups = array_chunk($pages, self::FALLBACK_PAGES_PER_SECTION);
        $sections = [];

        foreach ($groups as $idx => $group) {
            $start = $group[0]['page'];
            $end = end($group)['page'];
            $chars = array_sum(array_map(fn (array $p): int => mb_strlen($p['markdown']), $group));
            $label = $start === $end ? "Página {$start}" : 'Bloque '.($idx + 1)." (Páginas {$start}–{$end})";
            $sections[] = [
                'title' => $label,
                'level' => 1,
                'page_start' => $start,
                'page_end' => $end,
                'char_count' => $chars,
            ];
        }

        return $sections;
    }

    /**
     * Fragmentación estructural tipo MarkdownNodeParser + SentenceSplitter con overlap (0 tokens).
     *
     * @param  list<array{page: int, markdown: string}>  $pages
     * @param  list<array{title: string, level: int, page_start: int, page_end: int, char_count: int}>  $sections
     * @param  array<int, int>  $sectionIdMap
     * @return list<array<string, mixed>>
     */
    private function buildChunks(array $pages, array $sections, array $sectionIdMap): array
    {
        $chunks = [];
        $position = 0;
        $currentChapter = ($sections[0]['title'] ?? null) === 'Introducción / Preliminares'
            ? 'Introducción / Preliminares'
            : null;
        $currentSub = null;
        $currentSectionPos = 0;
        $overlapCarry = '';

        foreach ($pages as $entry) {
            $pageNum = $entry['page'];
            $markdown = $entry['markdown'];
            if ($markdown === '') {
                continue;
            }

            $blocks = $this->splitMarkdownBlocks($markdown);
            $buffer = $overlapCarry !== '' ? $overlapCarry."\n" : '';

            foreach ($blocks as $block) {
                $firstLine = trim(strtok($block, "\n") ?: '');
                $heading = $this->detectHeading($firstLine);
                if ($heading !== null) {
                    if (trim($buffer) !== '' && trim($buffer) !== trim($overlapCarry)) {
                        $sectionId = $sectionIdMap[$currentSectionPos] ?? $this->resolveSectionForPage($pageNum, $sections, $sectionIdMap);
                        $chunks[] = $this->formatChunk($materialId = null, $sectionId, $pageNum, $position++, $currentChapter, $currentSub, $buffer);
                        $buffer = '';
                        $overlapCarry = '';
                    }

                    if ($heading['level'] === 1) {
                        $currentChapter = $heading['title'];
                        $currentSub = null;
                    } else {
                        $currentSub = $heading['title'];
                    }

                    foreach ($sections as $secPos => $sec) {
                        if ($sec['title'] === $heading['title'] && $sec['page_start'] <= $pageNum && $sec['page_end'] >= $pageNum) {
                            $currentSectionPos = $secPos;
                            break;
                        }
                    }
                }

                $pieces = mb_strlen($block) > self::CHUNK_TARGET_CHARS
                    ? $this->splitBySentences($block, self::CHUNK_TARGET_CHARS)
                    : [$block];

                foreach ($pieces as $piece) {
                    $candidate = $buffer === '' ? $piece : $buffer."\n\n".$piece;
                    if ($buffer !== '' && mb_strlen($candidate) > self::CHUNK_TARGET_CHARS) {
                        $sectionId = $sectionIdMap[$currentSectionPos] ?? $this->resolveSectionForPage($pageNum, $sections, $sectionIdMap);
                        $chunks[] = $this->formatChunk(null, $sectionId, $pageNum, $position++, $currentChapter, $currentSub, $buffer);
                        $overlapCarry = $this->tailOverlap($buffer);
                        $buffer = $overlapCarry !== '' ? $overlapCarry."\n".$piece : $piece;
                    } else {
                        $buffer = $candidate;
                    }
                }
            }

            if (trim($buffer) !== '') {
                $sectionId = $sectionIdMap[$currentSectionPos] ?? $this->resolveSectionForPage($pageNum, $sections, $sectionIdMap);
                $chunks[] = $this->formatChunk(null, $sectionId, $pageNum, $position++, $currentChapter, $currentSub, $buffer);
                $overlapCarry = $this->tailOverlap($buffer);
            }
        }

        $resolvedMaterialId = $this->extractMaterialIdFromSectionMap($sectionIdMap);
        foreach ($chunks as &$chunk) {
            $chunk['material_id'] = $resolvedMaterialId;
        }

        return $chunks;
    }

    /**
     * @param  array<int, int>  $sectionIdMap
     */
    private function extractMaterialIdFromSectionMap(array $sectionIdMap): int
    {
        $firstSectionId = reset($sectionIdMap);
        if (! $firstSectionId) {
            return 0;
        }

        return (int) DB::table('book_sections')->where('id', $firstSectionId)->value('material_id');
    }

    /**
     * @return array<string, mixed>
     */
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

            if ($this->detectHeading($trimmed) !== null && $current !== []) {
                $blocks[] = implode("\n", $current);
                $current = [$line];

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

    /**
     * @param  list<array{title: string, level: int, page_start: int, page_end: int, char_count: int}>  $sections
     * @param  array<int, int>  $sectionIdMap
     */
    private function resolveSectionForPage(int $page, array $sections, array $sectionIdMap): ?int
    {
        $best = null;
        foreach ($sections as $pos => $sec) {
            if ($sec['page_start'] <= $page && $sec['page_end'] >= $page) {
                $best = $sectionIdMap[$pos] ?? $best;
            }
        }

        return $best ?? ($sectionIdMap[0] ?? null);
    }
}
