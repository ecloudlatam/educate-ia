<?php

namespace App\Library\Application;

final readonly class ManageMaterials
{
    public function __construct(private Ports\ManageMaterialsStore $store) {}

    public function table(string $kind, string $mode): object
    {
        return $this->store->table($kind, $mode);
    }

    public function sourcesList(string $kind): array
    {
        return $this->store->sourcesList($kind);
    }

    public function hasSource(string $kind, int $id): bool
    {
        return $this->store->hasSource($kind, $id);
    }

    public function pending(string $kind): bool
    {
        return $this->store->pending($kind);
    }

    public function processing(string $kind, int $id): object
    {
        return $this->store->processing($kind, $id);
    }

    public function find(string $kind, int $id): object
    {
        return $this->store->find($kind, $id);
    }

    public function update(string $kind, int $id, array $data): int
    {
        return $this->store->update($kind, $id, $data);
    }

    public function create(string $kind, array $data): int
    {
        return $this->store->create($kind, $data);
    }

    public function filterUsage(object $query, array $data): object
    {
        return $this->store->filterUsage($query, $data);
    }

    public function filterGroup(object $query, array $data): object
    {
        return $this->store->filterGroup($query, $data);
    }

    public function searchAuthor(object $q, string $search): object
    {
        return $this->store->searchAuthor($q, $search);
    }

    public function searchGroup(object $q, string $search): object
    {
        return $this->store->searchGroup($q, $search);
    }

    public function searchTitle(object $q, string $search): object
    {
        return $this->store->searchTitle($q,$search);
    }
}
