<?php

namespace App\Usage\Application\Ports;

interface InspectUsageStore
{
    public function scopedQuery(): object;

    public function getViewData(): array;

    public function groupFilterOptions(): array;

    public function userFilterOptions(): array;

    public function topology(string $mermaid): array;

    public function filterStatus(object $q, array $data): object;

    public function filterProvider(object $q, array $data): object;

    public function filterUser(object $q, array $data): object;

    public function filterGroup(object $q, array $data): object;

    public function searchMaterial(object $q, string $search): object;

    public function searchUser(object $q, string $search): object;
}
