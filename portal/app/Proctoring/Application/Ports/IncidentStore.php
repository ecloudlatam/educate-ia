<?php

namespace App\Proctoring\Application\Ports;

use App\Proctoring\Domain\StrikePolicy;

interface IncidentStore
{
    public function suspended(int $practiceLinkId, string $participantId): bool;

    public function count(int $id): int;

    public function link(int $id): ?object;

    public function record(int $id, string $kind, int $now, StrikePolicy $policy): array;
}
