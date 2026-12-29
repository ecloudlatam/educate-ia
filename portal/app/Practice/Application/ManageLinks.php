<?php

namespace App\Practice\Application;

final readonly class ManageLinks
{
    public function __construct(private Ports\ManageLinksStore $store) {}

    public function table(): object
    {
        return $this->store->table();
    }

    public function revoke(int $id): void
    {
        $this->store->revoke($id);
    }

    public function filterStatus(object $query, array $data): object
    {
        return $this->store->filterStatus($query, $data);
    }

    public function filterGroup(object $query, array $data): object
    {
        return $this->store->filterGroup($query, $data);
    }

    public function searchAuthor(object $q, string $search): object
    {
        return $this->store->searchAuthor($q, $search);
    }

    public function searchTitle(object $q, string $search): object
    {
        return $this->store->searchTitle($q, $search);
    }
}
