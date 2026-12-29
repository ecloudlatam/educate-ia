<?php

namespace App\Services;

use App\Access\Application\ManageModules;
use App\Access\Domain\Modules;
use App\Models\User;

class ModulePermissions extends Modules
{
    public static function ensureExists(): void
    {
        app(ManageModules::class)->ensure();
    }

    public static function syncForAcademic(User $user, array $selectedModules): void
    {
        app(ManageModules::class)->sync($user, $selectedModules);
    }

    public static function activeForUser(User $user): array
    {
        return app(ManageModules::class)->active($user, (string) $user->role);
    }

    public static function activeLabelsForUser(User $user): array
    {
        $labels = self::shortLabels();

        return array_values(array_map(
            fn (string $module): string => $labels[$module] ?? $module,
            self::activeForUser($user)
        ));
    }
}
