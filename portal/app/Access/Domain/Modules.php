<?php

namespace App\Access\Domain;

class Modules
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
            self::LIBRARY => 'Biblioteca e IA (Documentos, Planes de estudio y Rúbricas)',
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

    public static function grantsAll(string $role): bool
    {
        return in_array($role, ['superuser', 'representative'], true);
    }

    public static function selected(array $names): array
    {
        return array_values(array_intersect(self::all(), $names));
    }
}
