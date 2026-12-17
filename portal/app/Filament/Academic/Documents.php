<?php

namespace App\Filament\Academic;

use App\Filament\Pages\MaterialPage;

class Documents extends MaterialPage
{
    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $title = 'Documentos y preguntas';

    protected static ?int $navigationSort = 3;

    protected const KIND = 'questions';

    protected const LABEL = 'Crear cuestionario';

    protected const FIELD = 'Preguntas, una por línea';
}
