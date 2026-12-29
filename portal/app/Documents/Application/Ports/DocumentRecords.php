<?php

namespace App\Documents\Application\Ports;

interface DocumentRecords
{
    public function create(string $title, array $attributes): object;

    public function pending(): iterable;

    public function queued(int $id): ?object;

    public function update(int $id, string $expectedJob, array $changes): bool;
}
