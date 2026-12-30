<?php

namespace App\Questions\Application\Ports;

interface GenerationQueue
{
    public function enqueue(array $config): bool;

    public function recent(int $institutionId, int $userId): ?object;

    public function claim(int $id, array $config): bool;

    public function failed(int $id): void;
}
