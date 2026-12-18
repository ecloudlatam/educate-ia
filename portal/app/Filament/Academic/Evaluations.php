<?php

namespace App\Filament\Academic;

use App\Filament\Pages\Workspace;

class Evaluations extends Workspace
{
    public static function getRoutePath(): string
    {
        return '/evaluaciones';
    }

    public static function getNavigationLabel(): string
    {
        return 'Evaluaciones';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Evaluaciones';
    }

    public static function getNavigationSort(): ?int
    {
        return 1;
    }

    protected static ?string $navigationIcon = 'heroicon-o-microphone';

    public static function canAccess(): bool
    {
        return parent::canAccess() && auth()->user()->role === 'representative' && (auth()->user()->can('exams.manage') || auth()->user()->can('attempts.review'));
    }
}
