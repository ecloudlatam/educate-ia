<?php

namespace App\Filament\Academic;

use App\Filament\Pages\AcademicPage;
use App\Models\PracticeLink;
use App\Practice\Application\ManageLinks;
use App\Practice\Domain\LinkStatus;
use App\Services\ModulePermissions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;

class Links extends AcademicPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Historial de enlaces';

    protected static ?string $navigationGroup = 'Evaluaciones';

    protected static ?string $navigationIcon = 'heroicon-o-link';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.links';

    public static function canAccess(): bool
    {
        return parent::canAccess() && (auth()->user()?->can(ModulePermissions::EVALUATIONS) ?? false);
    }

    private function tableQuery(): Builder
    {
        return app(ManageLinks::class)->table();
    }

    private function publicUrl(PracticeLink $record): string
    {
        return route('practice.show', Crypt::decryptString($record->secret));
    }

    private function isActive(PracticeLink $record): bool
    {
        return LinkStatus::check($record, now()->timestamp) === null;
    }

    public function table(Table $table): Table
    {
        $tz = 'America/Guayaquil';

        return $table
            ->description('Hora de Ecuador continental · Cada enlace admite varios participantes sin cuenta.')
            ->query(fn (): Builder => $this->tableQuery())
            ->defaultSort('practice_links.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar por evaluación o académico…')
            ->columns([
                TextColumn::make('exam_title')
                    ->label('Evaluación')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => app(ManageLinks::class)->searchTitle($q, $search)),

                TextColumn::make('group_name')
                    ->label('Grupo')
                    ->badge()
                    ->color('info')
                    ->placeholder('Sin grupo')
                    ->sortable(),

                TextColumn::make('student_group_name')
                    ->label('Padrón estudiantes')
                    ->badge()
                    ->color('primary')
                    ->placeholder('Abierto'),

                TextColumn::make('author_name')
                    ->label('Académico')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => app(ManageLinks::class)->searchAuthor($q, $search)),

                TextColumn::make('created_at')
                    ->label('Creado (EC)')
                    ->sortable()
                    ->formatStateUsing(fn ($state) => now()->setTimestamp((int) $state)->timezone($tz)->format('d/m/Y H:i')),

                TextColumn::make('expires_at')
                    ->label('Vencimiento (EC)')
                    ->sortable()
                    ->formatStateUsing(fn ($state) => now()->setTimestamp((int) $state)->timezone($tz)->format('d/m/Y H:i')),

                TextColumn::make('attempts_count')
                    ->label('Intentos')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('status_label')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (PracticeLink $record): string => $this->isActive($record)
                        ? 'Activo'
                        : ($record->revoked_at ? 'Revocado' : 'Vencido'))
                    ->color(fn (string $state): string => match ($state) {
                        'Activo' => 'success',
                        'Revocado' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('public_url')
                    ->label('Enlace')
                    ->state(fn (PracticeLink $record): string => $this->isActive($record) ? $this->publicUrl($record) : '—')
                    ->limit(34)
                    ->copyable()
                    ->copyMessage('Enlace copiado al portapapeles')
                    ->tooltip('Haz clic para copiar el enlace'),
            ])
            ->filters([
                SelectFilter::make('group_id')
                    ->label('Grupo')
                    ->placeholder('Todos los grupos')
                    ->searchable()
                    ->options(fn () => $this->library()->groupOptions())
                    ->query(fn (Builder $query, array $data) => app(ManageLinks::class)->filterGroup($query, $data)),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->options([
                        'active' => 'Activos',
                        'revoked' => 'Revocados',
                        'expired' => 'Vencidos',
                    ])
                    ->query(fn (Builder $query, array $data) => app(ManageLinks::class)->filterStatus($query, $data)),
            ], layout: FiltersLayout::AboveContent)
            ->actions([
                Tables\Actions\Action::make('copy')
                    ->label('Copiar enlace')
                    ->icon('heroicon-o-clipboard-document')
                    ->color('gray')
                    ->visible(fn (PracticeLink $record) => $this->isActive($record))
                    ->extraAttributes(fn (PracticeLink $record) => [
                        'x-on:click.prevent' => 'navigator.clipboard.writeText('.json_encode($this->publicUrl($record)).').then(() => { $tooltip("Enlace copiado", { timeout: 1500 }); })',
                    ])
                    ->url(fn (PracticeLink $record) => $this->publicUrl($record)),

                Tables\Actions\Action::make('open')
                    ->label('Abrir')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->visible(fn (PracticeLink $record) => $this->isActive($record))
                    ->url(fn (PracticeLink $record) => $this->publicUrl($record), shouldOpenInNewTab: true),

                Tables\Actions\Action::make('revoke')
                    ->label('Revocar')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (PracticeLink $record) => $this->isActive($record))
                    ->requiresConfirmation()
                    ->modalDescription('Se cerrará el acceso, incluso para intentos en curso.')
                    ->action(function (PracticeLink $record): void {
                        abort_unless(static::canAccess(), 403);
                        app(ManageLinks::class)->revoke((int) $record->id);
                        Notification::make()->success()->title('Enlace revocado.')->send();
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Aún no hay enlaces generados')
            ->emptyStateDescription('Genera un enlace público desde Evaluaciones para verlo aquí.');
    }

    public function revokeAction(): Action
    {
        return Action::make('revoke')->label('Revocar')->color('danger')->requiresConfirmation()->modalDescription('Se cerrará el acceso, incluso para intentos en curso.')->action(function (array $arguments) {
            abort_unless(static::canAccess(), 403);
            app(ManageLinks::class)->revoke((int) $arguments['id']);
        });
    }
}
