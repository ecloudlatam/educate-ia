<?php

namespace App\Access\Application\Ports;

interface ManageGroupsStore
{
    public function professionals(): array;

    public function table(): object;

    public function memberNames(int $id): array;

    public function save(?int $id, array $data): void;

    public function remove(int $id): void;

    public function assign(int $teacherId, array $ids): void;

    public function invite(array $data, string $notice): array;

    public function searchGroup(object $q, string $search): object;
}
