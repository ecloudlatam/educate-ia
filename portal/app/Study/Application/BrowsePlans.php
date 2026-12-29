<?php

namespace App\Study\Application;

final readonly class BrowsePlans
{
    public function __construct(private Ports\BrowsePlansStore $store) {}

    public function documents(): array
    {
        return $this->store->documents();
    }

    public function table(): object
    {
        return $this->store->table();
    }

    public function find(int $planId, bool $withContent = false): ?object
    {
        return $this->store->find($planId, $withContent);
    }

    public function remove(int $id): void
    {
        $this->store->remove($id);
    }

    public function searchPlan(object $q, string $search): object
    {
        return $this->store->searchPlan($q, $search);
    }
}
