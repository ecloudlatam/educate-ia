<?php

namespace App\Services;

use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class ModulePermissions
{
    public const EVALUATIONS = 'module.evaluations';

    public const LIBRARY = 'module.library';

    public const STUDENT_GROUPS = 'module.student_groups';

    public const MONITORING = 'module.monitoring';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::EVALUATIONS,
            self::LIBRARY,
            self::STUDENT_GROUPS,
            self::MONITORING,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::EVALUATIONS => 'Evaluaciones y Enlaces',
            self::LIBRARY => 'Biblioteca e IA (Documentos, Generador de preguntas y Rúbricas)',
            self::STUDENT_GROUPS => 'Grupos de Estudiantes (Padrones y carga masiva)',
            self::MONITORING => 'Supervisión y Consumo IA (Grupos y Consumo API)',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function shortLabels(): array
    {
        return [
            self::EVALUATIONS => 'Evaluaciones',
            self::LIBRARY => 'Biblioteca e IA',
            self::STUDENT_GROUPS => 'Estudiantes',
            self::MONITORING => 'Consumo IA',
        ];
    }

    /**
     * @return list<string>
     */
    public static function defaultsForAcademic(): array
    {
        return [
            self::EVALUATIONS,
            self::LIBRARY,
            self::STUDENT_GROUPS,
            self::MONITORING,
        ];
    }

    public static function ensureExists(): void
    {
        foreach (self::all() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    /**
     * Sincroniza exclusivamente los permisos de módulos (Spatie direct permissions) para un académico.
     *
     * @param  array<int, string>  $selectedModules
     */
    public static function syncForAcademic(User $user, array $selectedModules): void
    {
        self::ensureExists();
        $valid = array_values(array_intersect(self::all(), $selectedModules));

        // Conserva otros permisos directos no-módulo si existieran y reemplaza solo el conjunto `module.*`
        $otherDirect = $user->getDirectPermissions()
            ->pluck('name')
            ->reject(fn (string $name): bool => in_array($name, self::all(), true))
            ->values()
            ->all();

        $user->syncPermissions([...$otherDirect, ...$valid]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @return list<string>
     */
    public static function activeForUser(User $user): array
    {
        if (in_array($user->role, ['superuser', 'representative'], true)) {
            return self::all();
        }

        return array_values(array_filter(
            self::all(),
            fn (string $module): bool => $user->can($module)
        ));
    }

    /**
     * @return list<string>
     */
    public static function activeLabelsForUser(User $user): array
    {
        $labels = self::shortLabels();

        return array_values(array_map(
            fn (string $module): string => $labels[$module] ?? $module,
            self::activeForUser($user)
        ));
    }
}
