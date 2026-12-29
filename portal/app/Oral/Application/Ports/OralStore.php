<?php

namespace App\Oral\Application\Ports;

interface OralStore
{
    public function branch(int $id): ?string;

    public function prepare(int $id, \Closure $operation): array;

    public function remember(int $id, string $knowledge, ?string $branch): void;

    public function results(int $attempt): ?array;

    public function save(int $attempt, array $texts, ?array $grade): void;
}
