<?php

namespace App\Usage\Application;

final readonly class InspectUsage
{
    public function __construct(private Ports\InspectUsageStore $store) {}

    public function scopedQuery(): object
    {
        return $this->store->scopedQuery();
    }

    public function getViewData(): array
    {
        return $this->store->getViewData();
    }

    public function groupFilterOptions(): array
    {
        return $this->store->groupFilterOptions();
    }

    public function userFilterOptions(): array
    {
        return $this->store->userFilterOptions();
    }

    public function topology(string $mermaid): array
    {
        return $this->store->topology($mermaid);
    }

    public function filterStatus(object $q, array $data): object
    {
        return $this->store->filterStatus($q, $data);
    }

    public function filterProvider(object $q, array $data): object
    {
        return $this->store->filterProvider($q, $data);
    }

    public function filterUser(object $q, array $data): object
    {
        return $this->store->filterUser($q, $data);
    }

    public function filterGroup(object $q, array $data): object
    {
        return $this->store->filterGroup($q, $data);
    }

    public function searchMaterial(object $q, string $search): object
    {
        return $this->store->searchMaterial($q, $search);
    }

    public function searchUser(object $q, string $search): object
    {
        return $this->store->searchUser($q, $search);
    }
}
