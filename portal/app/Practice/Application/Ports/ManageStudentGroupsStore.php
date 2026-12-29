<?php

namespace App\Practice\Application\Ports;

interface ManageStudentGroupsStore
{
    public function table(): object;

    public function canAccess(int $id): bool;

    public function members(int $id): object;

    public function remove(int $id): void;

    public function create(array $data): void;

    public function searchGroup(object $q, string $search): object;
}
