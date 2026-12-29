<?php

namespace App\Documents\Application\Ports;

interface IndexQueries
{
    public function slice(int $materialId, array $sectionIds = [], ?int $pageStart = null, ?int $pageEnd = null): array;

    public function sectionOptions(int $materialId): array;

    public function hasAnalysis(int $materialId): bool;

    public function overview(int $id): array;
}
