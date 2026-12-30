<?php

namespace App\Study\Application;

use App\Study\Application\Ports\PlanStore;
use App\Study\Domain\StudyRetrieval;

final readonly class RetrieveStudyEvidence
{
    public function __construct(private PlanStore $store) {}

    public function execute(int $materialId, string $question, array $sections, string $route, ?string $keywords = null): array
    {
        $targets = StudyRetrieval::targets($question, $sections, $route);
        $terms = StudyRetrieval::terms($keywords ?? $question);
        $evidence = [];
        $incomplete = count($targets) > 8;
        $limit = max(1, intdiv(8, min(8, count($targets))));
        foreach (array_slice($targets, 0, 8) as $target) {
            if (! $target) {
                $incomplete = true;

                continue;
            }
            $found = [];
            foreach ($this->store->chunksBetween($materialId, $target['page_start'], $target['page_end']) as $chunk) {
                $text = trim($chunk->content);
                if ($text === '') {
                    continue;
                }
                $normalized = StudyRetrieval::normalize($text);
                $hits = array_filter($terms, fn ($word) => str_contains($normalized, $word));
                if ($terms && ! $hits) {
                    continue;
                }
                $offset = $hits ? max(0, mb_strpos($normalized, reset($hits)) - 300) : 0;
                $found[] = ['score' => count($hits), 'text' => '[PDF pág. '.$chunk->page_number.'] '.str_replace(["\r", "\n"], ' ', mb_substr($text, $offset, 1250))];
                usort($found, fn ($a, $b) => $b['score'] <=> $a['score']);
                if (count($found) > $limit) {
                    array_pop($found);
                }
            }
            if (! $found) {
                $incomplete = true;

                continue;
            }
            $evidence[] = str_replace(["\r", "\n"], ' ', $target['title'])."\n".implode("\n", array_column($found, 'text'));
        }

        return [implode("\n\n", $evidence), $incomplete];
    }
}
