<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use BezhanSalleh\FilamentShield\Resources\RoleResource as ShieldRoleResource;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Form;
use Spatie\Permission\Models\Role;

class RoleResource extends ShieldRoleResource
{
    public const PERMISSIONS = [
        'representative' => [
            'workspace.representative' => 'Acceder al panel de representante',
            'teachers.manage' => 'Invitar y agrupar docentes',
            'exams.manage' => 'Gestionar evaluaciones y enlaces del instituto',
            'attempts.review' => 'Revisar intentos del instituto',
        ],
        'teacher' => [
            'workspace.teacher' => 'Acceder al panel docente',
            'students.manage' => 'Registrar estudiantes',
            'exams.manage' => 'Crear evaluaciones y enviar invitaciones',
            'attempts.review' => 'Revisar y calificar intentos',
        ],
    ];

    public static function form(Form $form): Form
    {
        return $form->schema([
            CheckboxList::make('permissions')
                ->label('Permisos del rol')
                ->options(fn (?Role $record): array => self::PERMISSIONS[$record?->name] ?? []),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }
}
