<?php

namespace App\Documents\Application;

use App\Documents\Application\Ports\IndexStore;
use App\Documents\Application\Ports\PageAnalysis;
use App\Documents\Domain\IndexPolicy;

class BuildDocumentIndex
{
    private const PAGE_BATCH_SIZE = 8;

    public function __construct(
        private IndexStore $store,
        private PageAnalysis $interpreter,
        private IndexPolicy $policy,
    ) {}

    public function indexPages(int $materialId, array $pages, ?float $deadline = null, ?callable $onReady = null): ?array
    {
        $interpreter = $this->interpreter;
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
        $revision = hash('sha256', json_encode(['semantic-v1', $interpreter->modelName(), $pages], JSON_THROW_ON_ERROR));
        $cached = $this->store->cached($materialId, $revision);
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
                    } elseif ($segAction === 'section' && $segTitle !== '' && ! $this->policy->isNonIndexCallout($segTitle, 1)) {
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
                    'model' => $interpreter->modelName(),
                    'analysis' => json_encode($analysis + ['header' => $p['header'], 'footer' => $p['footer']], JSON_THROW_ON_ERROR),
                ];
                foreach ($analysis['segments'] as $segment) {
                    $segAction = $segment['action'];
                    $segTitle = trim((string) ($segment['title'] ?? ''));
                    if ($segAction === 'chapter' && $segTitle !== '') {
                        $activeChapterTitle = $segTitle;
                        $activeSectionTitle = null;
                    } elseif ($segAction === 'section' && $segTitle !== '' && ! $this->policy->isNonIndexCallout($segTitle, 1)) {
                        $activeSectionTitle = $segTitle;
                    }
                }
            }
            if ($rowsToInsert !== []) {
                $this->store->saveAnalyses($rowsToInsert);
            }
        }

        [$detected, $chunks] = $this->policy->build($materialId, $pages, $resolvedAnalyses);
        if ($onReady) {
            $onReady();
        }

        return $this->store->publish($materialId, $revision, $detected, $chunks, $maxPage);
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
        $original = $this->store->originals($materialId);
        if ($original) {
            return $this->indexPages($materialId, $original);
        }
        $storedChunks = $this->store->chunks($materialId);
        if (! $storedChunks) {
            return $this->indexPlainText($materialId, $this->store->plainText($materialId));
        }

        $pagesByNum = [];
        $previousChunkText = '';
        foreach ($storedChunks as $chunk) {
            $pageNum = max(1, (int) $chunk->page_number);
            $raw = trim((string) $chunk->content);
            if ($raw === '') {
                continue;
            }
            $deduped = $this->policy->stripLeadingOverlap($previousChunkText, $raw);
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
}
