<?php

namespace App\Practice\Application;

final readonly class ManageStudentGroups
{
    public function __construct(private Ports\ManageStudentGroupsStore $store) {}

    public function table(): object
    {
        return $this->store->table();
    }

    public function canAccess(int $id): bool
    {
        return $this->store->canAccess($id);
    }

    public function members(int $id): object
    {
        return $this->store->members($id);
    }

    public function remove(int $id): void
    {
        $this->store->remove($id);
    }

    public function create(array $data): void
    {
        $this->store->create($data);
    }

    public function searchGroup(object $q, string $search): object
    {
        return $this->store->searchGroup($q, $search);
    }
}
