<?php

namespace App\Access\Application;

final readonly class ManageGroups
{
    public function __construct(private Ports\ManageGroupsStore $store) {}

    public function professionals(): array
    {
        return $this->store->professionals();
    }

    public function table(): object
    {
        return $this->store->table();
    }

    public function memberNames(int $id): array
    {
        return $this->store->memberNames($id);
    }

    public function save(?int $id, array $data): void
    {
        $this->store->save($id, $data);
    }

    public function remove(int $id): void
    {
        $this->store->remove($id);
    }

    public function assign(int $teacherId, array $ids): void
    {
        $this->store->assign($teacherId, $ids);
    }

    public function invite(array $data, string $notice): array
    {
        return $this->store->invite($data, $notice);
    }

    public function searchGroup(object $q, string $search): object
    {
        return $this->store->searchGroup($q, $search);
    }
}
