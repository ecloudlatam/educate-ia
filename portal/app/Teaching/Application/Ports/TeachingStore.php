<?php

namespace App\Teaching\Application\Ports;

interface TeachingStore
{
    public function exists(int $tenant, string $email): bool;

    public function register(int $tenant, array $data): void;

    public function createExam(array $values): void;

    public function exam(object $user, int $exam): ?object;

    public function student(int $tenant, int $id): ?object;

    public function invite(int $exam, int $student, string $hash, int $created, int $expires): void;

    public function attempt(object $user, int $attempt): ?object;

    public function details(int $attempt): array;

    public function grade(int $attempt, array $data): void;
}
