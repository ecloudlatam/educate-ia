<?php

namespace App\Filament\Academic;

use App\Filament\Pages\AcademicPage;
use App\Models\PracticeLink;
use App\Services\ModulePermissions;
use App\Services\Practices;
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
use Illuminate\Support\Facades\DB;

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
        $user = auth()->user();

        return PracticeLink::query()
            ->join('exams', 'practice_links.exam_id', '=', 'exams.id')
            ->join('users', 'users.id', '=', 'practice_links.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'exams.group_id')
            ->leftJoin('student_groups', 'student_groups.id', '=', 'practice_links.student_group_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'exams'))
            ->select([
                'practice_links.*',
                'exams.title as exam_title',
                'groups.name as group_name',
                'student_groups.name as student_group_name',
                'users.name as author_name',
                DB::raw('(select count(*) from attempts where attempts.practice_link_id = practice_links.id) as attempts_count'),
            ]);
    }

    private function publicUrl(PracticeLink $record): string
    {
        return route('practice.show', Crypt::decryptString($record->secret));
    }

    private function isActive(PracticeLink $record): bool
    {
        return empty($record->revoked_at) && (int) $record->expires_at > now()->timestamp;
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
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(exams.title) like ?', ['%'.mb_strtolower($search).'%'])),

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
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(users.name) like ?', ['%'.mb_strtolower($search).'%'])),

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
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('exams.group_id', (int) $data['value'])
                        : $query),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->options([
                        'active' => 'Activos',
                        'revoked' => 'Revocados',
                        'expired' => 'Vencidos',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $now = now()->timestamp;

                        return match ($data['value'] ?? null) {
                            'active' => $query->whereNull('practice_links.revoked_at')->where('practice_links.expires_at', '>', $now),
                            'revoked' => $query->whereNotNull('practice_links.revoked_at'),
                            'expired' => $query->whereNull('practice_links.revoked_at')->where('practice_links.expires_at', '<=', $now),
                            default => $query,
                        };
                    }),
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
                        $owned = $this->library()->links()->where('practice_links.id', $record->id)->firstOrFail();
                        DB::table('practice_links')->where('id', $owned->id)->update(['revoked_at' => now()->timestamp]);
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
            $record = $this->library()->links()->where('practice_links.id', $arguments['id'])->firstOrFail();
            DB::table('practice_links')->where('id', $record->id)->update(['revoked_at' => now()->timestamp]);
        });
    }
}
