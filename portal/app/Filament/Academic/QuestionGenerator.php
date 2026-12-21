<?php

namespace App\Filament\Academic;

use App\Filament\Pages\MaterialPage;

class QuestionGenerator extends MaterialPage
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $title = 'Generador de preguntas';

    protected static ?string $navigationLabel = 'Generador de preguntas';

    protected static ?int $navigationSort = 2;

    protected const KIND = 'questions';

    protected const MODE = 'generator';

    protected const FIELD = 'Preguntas, una por línea';

    public static function getRoutePath(): string
    {
        return '/generador-preguntas';
    }
}
