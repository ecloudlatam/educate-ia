<?php

namespace App\Filament\Academic;

use App\Filament\Pages\AcademicPage;
use Filament\Actions\Action;
use Illuminate\Support\Facades\DB;

class Links extends AcademicPage
{
    protected static ?string $title = 'Historial de enlaces';

    protected static ?string $navigationIcon = 'heroicon-o-link';

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.links';

    protected function getViewData(): array
    {
        return ['links' => $this->library()->links()->latest('practice_links.id')->get()];
    }

    public function revokeAction(): Action
    {
        return Action::make('revoke')->label('Revocar')->color('danger')->requiresConfirmation()->modalDescription('Se cerrará el acceso, incluso para intentos en curso.')->action(function (array $arguments) {
            $record = $this->library()->links()->where('practice_links.id', $arguments['id'])->firstOrFail();
            DB::table('practice_links')->where('id', $record->id)->update(['revoked_at' => now()->timestamp]);
        });
    }
}
