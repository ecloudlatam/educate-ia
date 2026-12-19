<?php

namespace App\Filament\Academic;

use App\Filament\Pages\Workspace;
use App\Services\ModulePermissions;

class Results extends Workspace
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static string $view = 'filament.results';

    public static function getRoutePath(): string
    {
        return '/resultados';
    }

    public static function getNavigationLabel(): string
    {
        return 'Resultados';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Evaluaciones';
    }

    public static function getNavigationSort(): ?int
    {
        return 3;
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && auth()->user()->can('attempts.review')
            && auth()->user()->can(ModulePermissions::EVALUATIONS);
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
