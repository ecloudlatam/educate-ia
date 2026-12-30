<?php

namespace App\Study\Application\Ports;

interface PlanStore
{
    public function source(int $institution, int $id): ?object;

    public function chunksBetween(int $materialId, int $start, int $end): iterable;

    public function passages(int $materialId): array;

    public function sample(int $materialId): string;

    public function hasChunks(int $materialId): bool;

    public function history(int $id): array;

    public function loadSections(int $materialId): array;

    public function loadAvailableImages(object $plan): array;

    public function create(object $user, object $source, int $materialId, string $planTitle, string $methodology, string $threadId, array $response): int;

    public function commitTurn(object $snapshot, string $message, array $changes, string $reply, array $meta): void;

    public function recordConsumptionLogs(array $logs, object $user, int $materialId, ?int $groupId): void;
}
