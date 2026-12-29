<?php

namespace App\Access\Application;

final readonly class ManageRoleGrants
{
    public function __construct(private Ports\RoleGrants $store) {}

    public function names(object $role): array
    {
        return $this->store->names($role);
    }

    public function update(object $role, array $allowed, array $requested): void
    {
        $this->store->sync($role, array_values(array_intersect($allowed, $requested)));
    }
}
