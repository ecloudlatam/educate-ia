<?php

namespace App\Library\Application\Ports;

interface ManageMaterialsStore
{
    public function table(string $kind, string $mode): object;

    public function sourcesList(string $kind): array;

    public function hasSource(string $kind, int $id): bool;

    public function pending(string $kind): bool;

    public function processing(string $kind, int $id): object;

    public function find(string $kind, int $id): object;

    public function update(string $kind, int $id, array $data): int;

    public function create(string $kind, array $data): int;

    public function filterUsage(object $query, array $data): object;

    public function filterGroup(object $query, array $data): object;

    public function searchAuthor(object $q, string $search): object;

    public function searchGroup(object $q, string $search): object;

    public function searchTitle(object $q, string $search): object;
}
