<?php

namespace App\Access\Application\Ports;

interface RoleGrants
{
    public function names(object $role): array;

    public function sync(object $role, array $names): void;
}
