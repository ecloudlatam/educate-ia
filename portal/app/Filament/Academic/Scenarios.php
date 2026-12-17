<?php

namespace App\Filament\Academic;

use App\Filament\Pages\MaterialPage;

class Scenarios extends MaterialPage
{
    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $title = 'Escenarios';

    protected static ?int $navigationSort = 1;

    protected const KIND = 'scenario';

    protected const LABEL = 'Crear escenario';

    protected const FIELD = 'Contexto de la simulación';
}
