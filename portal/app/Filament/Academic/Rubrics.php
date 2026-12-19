<?php

namespace App\Filament\Academic;

use App\Filament\Pages\MaterialPage;

class Rubrics extends MaterialPage
{
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $title = 'Rúbricas';

    protected static ?int $navigationSort = 3;

    protected const KIND = 'rubric';

    protected const MODE = 'rubric';

    protected const LABEL = 'Crear rúbrica';

    protected const FIELD = 'Criterios y puntuación';
}
