<?php

namespace App\Filament\Academic;

use App\Filament\Pages\MaterialPage;

class Documents extends MaterialPage
{
    protected static ?string $navigationIcon = 'heroicon-o-document-arrow-up';

    protected static ?string $title = 'Documentos';

    protected static ?string $navigationLabel = 'Documentos';

    protected static ?int $navigationSort = 1;

    protected const KIND = 'questions';

    protected const MODE = 'documents';

    protected const LABEL = 'Extraer de documento';

    protected const FIELD = 'Contenido extraído';
}
