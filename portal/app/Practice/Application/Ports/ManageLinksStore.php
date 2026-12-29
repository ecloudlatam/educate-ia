<?php

namespace App\Practice\Application\Ports;

interface ManageLinksStore
{
    public function table(): object;

    public function revoke(int $id): void;

    public function filterStatus(object $query, array $data): object;

    public function filterGroup(object $query, array $data): object;

    public function searchAuthor(object $q, string $search): object;

    public function searchTitle(object $q, string $search): object;
}
