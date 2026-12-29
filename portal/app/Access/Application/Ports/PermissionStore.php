<?php

namespace App\Access\Application\Ports;

interface PermissionStore
{
    public function ensure(array $names): void;

    public function replace(object $user, array $managed, array $valid): void;

    public function allows(object $user, string $module): bool;
}
