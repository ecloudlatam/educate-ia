<?php

namespace App\Services;

use App\Documents\Application\BuildDocumentIndex;
use App\Documents\Application\Ports\IndexQueries;

/** Compatibility entry point for question and study-plan consumers. */
final readonly class BookIndexer
{
    public function __construct(private BuildDocumentIndex $builder, private IndexQueries $queries) {}

    public function indexPages(int $materialId, array $pages, ?float $deadline = null, ?callable $onReady = null): ?array
    {
        return $this->builder->indexPages($materialId, $pages, $deadline, $onReady);
    }

    public function indexPlainText(int $materialId, string $text): array
    {
        return $this->builder->indexPlainText($materialId, $text);
    }

    public function reindexFromStoredChunks(int $materialId): array
    {
        return $this->builder->reindexFromStoredChunks($materialId);
    }

    public function slice(int $materialId, array $sectionIds = [], ?int $pageStart = null, ?int $pageEnd = null): array
    {
        return $this->queries->slice($materialId, $sectionIds, $pageStart, $pageEnd);
    }

    public function sectionOptions(int $materialId): array
    {
        return $this->queries->sectionOptions($materialId);
    }

    public function hasAnalysis(int $materialId): bool
    {
        return $this->queries->hasAnalysis($materialId);
    }
}
