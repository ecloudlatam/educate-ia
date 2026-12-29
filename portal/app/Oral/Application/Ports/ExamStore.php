<?php

namespace App\Oral\Application\Ports;

interface ExamStore
{
    public function attempt(string $token): ?object;

    public function validLink(int $id): bool;

    public function exam(int $id): ?object;

    public function reference(int $studentId): ?string;

    public function verify(int $id, string $binding): bool;

    public function locked(int $id, callable $work): array;

    public function summary(object $attempt): array;

    public function position(int $id, int $now): int;

    public function finish(int $id, int $now): void;

    public function answer(int $id, int $position): ?object;

    public function call(string $binding): ?object;

    public function used(string $conversation): bool;

    public function addCall(array $values): void;

    public function addAnswer(array $values): void;

    public function confirm(int $id, int $position, string $conversation, int $now): bool;
}
