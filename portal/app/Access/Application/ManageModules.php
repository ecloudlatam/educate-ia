<?php

namespace App\Access\Application;

use App\Access\Domain\Modules;

final class ManageModules
{
    public function __construct(private Ports\PermissionStore $store) {}

    public function ensure(): void
    {
        $this->store->ensure(Modules::all());
    }

    public function sync(object $user, array $names): void
    {
        $this->ensure();
        $this->store->replace($user, Modules::all(), Modules::selected($names));
    }

    public function active(object $user, string $role): array
    {
        if (Modules::grantsAll($role)) {
            return Modules::all();
        }

        return array_values(array_filter(Modules::all(), fn ($name) => $this->store->allows($user, $name)));
    }
}
