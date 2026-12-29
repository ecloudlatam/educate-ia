<?php

namespace App\Documents\Application\Ports;

interface IndexStore
{
    public function cached(int $id, string $revision): array;

    public function saveAnalyses(array $rows): void;

    public function publish(int $materialId, string $revision, array $detected, array $chunks, int $maxPage): array;

    public function originals(int $materialId): array;

    public function chunks(int $materialId): array;

    public function plainText(int $materialId): string;
}
