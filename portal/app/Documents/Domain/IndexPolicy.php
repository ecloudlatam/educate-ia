<?php

namespace App\Documents\Domain;

use voku\helper\ASCII;

final class IndexPolicy
{
    private const CHUNK_TARGET_CHARS = 2400;

    private const CHUNK_OVERLAP_CHARS = 240;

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

    public function build(int $materialId, array $pages, array $resolvedAnalyses): array
    {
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

        $chunks = [];
        foreach ($parts as [$number, $chapter, $sub, $text]) {
            foreach ($this->chunkText($text) as $piece) {
                $chunks[] = $this->formatChunk($materialId, $sub ?? $chapter, $number, count($chunks),
                    $detected[$chapter]['title'] ?? null, $detected[$sub]['title'] ?? null, $piece);
            }
        }

        return [$detected, $chunks];
    }

    private function normalizeSectionKey(string $title): string
    {
        $ascii = strtolower(ASCII::to_ascii($title, 'en', replace_single_chars_only: false));
        $clean = preg_replace('/[^a-z0-9\s]+/', ' ', $ascii) ?? $ascii;
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? trim($clean);

        return $clean;
    }

    public function isNonIndexCallout(string $title, int $distinctPages): bool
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

    public function stripLeadingOverlap(string $previous, string $current): string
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
