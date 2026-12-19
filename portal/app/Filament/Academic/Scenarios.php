<?php

namespace App\Filament\Academic;

use App\Filament\Pages\MaterialPage;

class Scenarios extends MaterialPage
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Escenarios';

    protected const KIND = 'scenario';

    protected const MODE = 'scenario';

    protected const LABEL = 'Crear escenario';

    protected const FIELD = 'Contexto';

    public static function canAccess(): bool
    {
        return false;
    }
}
