<?php

namespace App\Filament\Pages;

use App\Filament\Academic\ApiConsumptions;
use App\Filament\Academic\Documents;
use App\Filament\Academic\Links;
use App\Filament\Academic\StudentGroups;
use App\Models\Attempt;
use App\Models\Group;
use App\Models\Institution;
use App\Models\User;
use App\Services\AccountInvitations;
use App\Services\BookIndexer;
use App\Services\ModulePermissions;
use App\Services\Practices;
use App\Services\ProctoringTracker;
use App\Services\Questionnaire;
use App\Services\TeachingExamples;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Workspace extends Page implements HasTable
{
    use InteractsWithTable;

    public int $examsVersion = 0;

    protected static string $view = 'filament.workspace';

    public static function getRoutePath(): string
    {
        return '/';
    }

    protected static ?string $navigationIcon = 'heroicon-o-home';

    public static function getNavigationLabel(): string
    {
        return match (Filament::getCurrentPanel()?->getId()) {
            'superuser' => 'Instituciones',
            'representative' => 'Académicos',
            default => 'Evaluaciones',
        };
    }

    public static function getNavigationGroup(): ?string
    {
        return match (Filament::getCurrentPanel()?->getId()) {
            'superuser' => null,
            'representative' => 'Organización',
            default => 'Evaluaciones',
        };
    }

    public static function getNavigationSort(): ?int
    {
        return match (Filament::getCurrentPanel()?->getId()) {
            'representative' => 2,
            default => 1,
        };
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        $panel = Filament::getCurrentPanel();

        return $panel && (Filament::auth()->user()?->canAccessPanel($panel) ?? false);
    }

    public static function shouldRegisterNavigation(): bool
    {
        $panel = Filament::getCurrentPanel();
        $user = Filament::auth()->user();
        if ($panel?->getId() === 'teacher' && $user && ! $user->can(ModulePermissions::EVALUATIONS)) {
            return false;
        }

        return static::canAccess();
    }

    public function mount(): void
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();
        if ($user && $user->role === 'teacher' && static::class === self::class && ! $user->can(ModulePermissions::EVALUATIONS)) {
            if ($user->can(ModulePermissions::LIBRARY)) {
                $this->redirect(Documents::getUrl(panel: 'teacher'));

                return;
            }
            if ($user->can(ModulePermissions::STUDENT_GROUPS)) {
                $this->redirect(StudentGroups::getUrl(panel: 'teacher'));

                return;
            }
            if ($user->can(ModulePermissions::MONITORING)) {
                $this->redirect(ApiConsumptions::getUrl(panel: 'teacher'));

                return;
            }
            abort(403, 'El representante aún no te ha habilitado módulos en esta institución.');
        }
    }

    private function workspaceMode(): string
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();
        if (! $user || $user->role === 'superuser') {
            return 'administration';
        }
        if ($user->role === 'representative' && static::class === self::class) {
            return 'representative';
        }

        return 'dashboard';
    }

    protected function getViewData(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $mode = $this->workspaceMode();
        if ($mode === 'administration') {
            return ['content' => 'administration'];
        }

        $institution = DB::table('institutions')->find($user->institution_id);
        if ($mode === 'representative') {
            return [
                'content' => 'representative',
                'institution' => $institution,
            ];
        }

        return [
            'content' => 'dashboard',
            'institution' => $institution,
        ];
    }

    private function attemptsBaseQuery(): Builder
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();
        if (! $user || $user->role === 'superuser' || ! $user->can('attempts.review') || ! $user->can(ModulePermissions::EVALUATIONS)) {
            return Attempt::query()->whereRaw('1 = 0');
        }

        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';

        return Attempt::query()
            ->join('exams', 'attempts.exam_id', '=', 'exams.id')
            ->leftJoin('groups', 'groups.id', '=', 'exams.group_id')
            ->leftJoin('students', 'attempts.student_id', '=', 'students.id')
            ->tap(fn (Builder $query) => Practices::applyScope($query, $user, 'exams'))
            ->select([
                'attempts.*',
                'exams.title as exam_title',
                'exams.syllabus as exam_syllabus',
                'groups.name as group_name',
                DB::raw('coalesce(attempts.participant, students.name) as display_name'),
                DB::raw("{$dateExpr} as effective_at"),
                DB::raw('(select count(*) from camera_warnings where camera_warnings.attempt_id = attempts.id) as warnings_count'),
            ]);
    }

    private function availableMonths(): array
    {
        $tz = 'America/Guayaquil';
        $monthsEs = [
            '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
            '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
            '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre',
        ];

        $timestamps = $this->attemptsBaseQuery()
            ->reorder()
            ->pluck('effective_at')
            ->filter()
            ->all();

        $keys = collect($timestamps)
            ->map(fn ($ts) => now()->setTimestamp((int) $ts)->timezone($tz)->format('Y-m'))
            ->push(now()->timezone($tz)->format('Y-m'))
            ->unique()
            ->sortDesc()
            ->values();

        $options = [];
        foreach ($keys as $ym) {
            [$yr, $mo] = explode('-', $ym);
            $options[$ym] = ($monthsEs[$mo] ?? $mo).' '.$yr;
        }

        return $options;
    }

    private function availableCedulas(): array
    {
        return $this->attemptsBaseQuery()
            ->reorder()
            ->whereNotNull('attempts.participant_id')
            ->where('attempts.participant_id', '!=', '')
            ->distinct()
            ->orderBy('attempts.participant_id')
            ->pluck('attempts.participant_id', 'attempts.participant_id')
            ->all();
    }

    private function availableExams(): array
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();
        if (! $user || $user->role === 'superuser' || ! $user->can('attempts.review')) {
            return [];
        }

        return Practices::applyScope(DB::table('exams'), $user, 'exams')
            ->orderBy('title')
            ->pluck('title', 'id')
            ->all();
    }

    private function availableGroups(): array
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();
        if (! $user || $user->role === 'superuser') {
            return [];
        }

        return (new Practices($user))->groupOptions();
    }

    private function institutionGroupOptions(): array
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();
        if (! $user || ! $user->institution_id) {
            return [];
        }

        return DB::table('groups')
            ->where('institution_id', $user->institution_id)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function reportPdfUrl(): string
    {
        $params = array_filter([
            'group_id' => $this->tableFilters['group_id']['value'] ?? null,
            'cedula' => $this->tableFilters['cedula']['value'] ?? null,
            'month' => $this->tableFilters['month']['value'] ?? null,
            'exam_id' => $this->tableFilters['exam_id']['value'] ?? null,
            'status' => $this->tableFilters['status']['value'] ?? null,
        ], fn ($value) => filled($value) && $value !== 'all');

        return route('attempts.report.pdf', $params);
    }

    public function table(Table $table): Table
    {
        return match ($this->workspaceMode()) {
            'administration' => $this->institutionsTable($table),
            'representative' => $this->teachersTable($table),
            default => $this->attemptsTable($table),
        };
    }

    private function institutionsTable(Table $table): Table
    {
        return $table
            ->heading('Instituciones registradas')
            ->description('Cada enlace de activación dura 24 horas. Puedes reenviar una invitación un minuto después del último envío.')
            ->query(fn (): Builder => Institution::query()
                ->leftJoin('users', function ($join) {
                    $join->on('users.institution_id', '=', 'institutions.id')->where('users.role', 'representative');
                })
                ->select([
                    'institutions.*',
                    'users.name as representative_name',
                    'users.email as representative_email',
                    'users.id as representative_id',
                    'users.pending_activation',
                ]))
            ->defaultSort('institutions.name', 'asc')
            ->searchable()
            ->searchPlaceholder('Buscar institución, representante o correo…')
            ->columns([
                TextColumn::make('name')
                    ->label('Institución')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(institutions.name) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('representative_name')
                    ->label('Representante')
                    ->placeholder('Sin asignar')
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(coalesce(users.name, \'\')) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('representative_email')
                    ->label('Correo')
                    ->placeholder('—')
                    ->copyable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(coalesce(users.email, \'\')) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('status_label')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (Institution $record): string => $record->pending_activation
                        ? 'Pendiente de activación'
                        : ($record->representative_id ? 'Cuenta activa' : 'Sin representante'))
                    ->color(fn (string $state): string => match ($state) {
                        'Cuenta activa' => 'success',
                        'Pendiente de activación' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->options([
                        'active' => 'Cuenta activa',
                        'pending' => 'Pendiente de activación',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'active' => $query->whereNotNull('users.id')->where('users.pending_activation', false),
                        'pending' => $query->where('users.pending_activation', true),
                        default => $query,
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->actions([
                Tables\Actions\Action::make('resend')
                    ->label('Reenviar invitación')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('gray')
                    ->visible(fn (Institution $record) => (bool) $record->pending_activation && $record->representative_id)
                    ->action(function (Institution $record): void {
                        $rep = User::query()->where('role', 'representative')->where('pending_activation', true)->findOrFail($record->representative_id);
                        $result = app(AccountInvitations::class)->send($rep, 'Invitación reenviada.');
                        $notification = Notification::make()->title($result['message']);
                        $result['ok'] ? $notification->success()->send() : $notification->warning()->send();
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Aún no hay instituciones')
            ->emptyStateDescription('Usa «Crear institución» arriba para registrar la primera institución.');
    }

    private function teachersTable(Table $table): Table
    {
        /** @var User $actor */
        $actor = Filament::auth()->user();

        return $table
            ->heading('Académicos')
            ->description('Administra grupos, permisos por módulo y reenvía invitaciones pendientes.')
            ->query(fn (): Builder => User::query()
                ->where('institution_id', $actor->institution_id)
                ->where('role', 'teacher'))
            ->defaultSort('teacher_group', 'asc')
            ->searchable()
            ->searchPlaceholder('Buscar académico, correo o grupo…')
            ->columns([
                TextColumn::make('name')
                    ->label('Académico')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(users.name) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('email')
                    ->label('Correo')
                    ->copyable()
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(users.email) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('assigned_groups')
                    ->label('Grupos')
                    ->badge()
                    ->color('info')
                    ->state(function (User $record): array {
                        $names = $record->groups()->orderBy('groups.name')->pluck('groups.name')->all();

                        return $names !== [] ? $names : ($record->teacher_group ? [$record->teacher_group] : []);
                    })
                    ->placeholder('Sin grupo'),

                TextColumn::make('active_modules')
                    ->label('Módulos activos')
                    ->badge()
                    ->color('primary')
                    ->state(fn (User $record): array => ModulePermissions::activeLabelsForUser($record))
                    ->placeholder('Sin módulos'),

                TextColumn::make('status_label')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (User $record): string => $record->pending_activation ? 'Invitación pendiente' : 'Activo')
                    ->color(fn (string $state): string => $state === 'Activo' ? 'success' : 'warning'),
            ])
            ->filters([
                SelectFilter::make('group_id')
                    ->label('Grupo')
                    ->placeholder('Todos los grupos')
                    ->searchable()
                    ->options(fn () => $this->institutionGroupOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('groups', fn (Builder $g) => $g->where('groups.id', (int) $data['value']))
                        : $query),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->options([
                        'active' => 'Activos',
                        'pending' => 'Invitación pendiente',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'active' => $query->where('pending_activation', false),
                        'pending' => $query->where('pending_activation', true),
                        default => $query,
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(2)
            ->actions([
                Tables\Actions\Action::make('editModules')
                    ->label('Módulos')
                    ->icon('heroicon-o-shield-check')
                    ->color('primary')
                    ->visible(fn () => auth()->user()->can('teachers.manage'))
                    ->modalHeading(fn (User $record) => 'Permisos de módulos · '.$record->name)
                    ->modalDescription('Activa o desactiva los paquetes de módulos disponibles para este académico (Spatie Permission).')
                    ->fillForm(fn (User $record) => ['modules' => ModulePermissions::activeForUser($record)])
                    ->form([
                        CheckboxList::make('modules')
                            ->label('Paquetes habilitados')
                            ->options(ModulePermissions::options())
                            ->columns(1),
                    ])
                    ->action(function (User $record, array $data): void {
                        abort_unless(auth()->user()->can('teachers.manage') && auth()->user()->institution_id === $record->institution_id && $record->role === 'teacher', 403);
                        ModulePermissions::syncForAcademic($record, $data['modules'] ?? []);
                        Notification::make()->success()->title('Permisos de módulos actualizados.')->send();
                    }),

                Tables\Actions\Action::make('editGroup')
                    ->label('Grupos')
                    ->icon('heroicon-o-user-group')
                    ->color('gray')
                    ->visible(fn () => auth()->user()->can('teachers.manage'))
                    ->fillForm(fn (User $record) => ['group_ids' => $record->groupIds()])
                    ->form([
                        Select::make('group_ids')
                            ->label('Grupos asignados')
                            ->multiple()
                            ->searchable()
                            ->options(fn () => $this->institutionGroupOptions())
                            ->helperText('El académico podrá crear y ver todas las evaluaciones y materiales de los grupos asignados más el grupo General.'),
                    ])
                    ->action(function (User $record, array $data): void {
                        abort_unless(auth()->user()->can('teachers.manage') && auth()->user()->institution_id === $record->institution_id && $record->role === 'teacher', 403);
                        $record->syncInstitutionGroups($data['group_ids'] ?? []);
                        Notification::make()->success()->title('Grupos actualizados.')->send();
                    }),

                Tables\Actions\Action::make('resend')
                    ->label('Reenviar invitación')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('warning')
                    ->visible(fn (User $record) => auth()->user()->can('teachers.manage') && (bool) $record->pending_activation)
                    ->action(function (User $record): void {
                        abort_unless(auth()->user()->can('teachers.manage') && auth()->user()->institution_id === $record->institution_id && $record->role === 'teacher' && $record->pending_activation, 403);
                        $result = app(AccountInvitations::class)->send($record, 'Invitación reenviada.');
                        $notification = Notification::make()->title($result['message']);
                        $result['ok'] ? $notification->success()->send() : $notification->warning()->send();
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Aún no hay académicos registrados')
            ->emptyStateDescription('Usa «Invitar académico» arriba para añadir al equipo académico.');
    }

    private function attemptsTable(Table $table): Table
    {
        $tz = 'America/Guayaquil';
        $maxStrikes = app(ProctoringTracker::class)->maxStrikes();
        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';

        return $table
            ->heading('Intentos y reportes PDF')
            ->description('Busca o filtra por cédula, mes, evaluación o estado y descarga el reporte consolidado o individual en PDF.')
            ->query(fn (): Builder => $this->attemptsBaseQuery())
            ->defaultSort('attempts.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar por nombre, cédula o evaluación…')
            ->columns([
                TextColumn::make('effective_at')
                    ->label('Fecha (EC)')
                    ->formatStateUsing(fn ($state) => $state ? now()->setTimestamp((int) $state)->timezone($tz)->format('d/m/Y H:i') : '—')
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderByRaw("{$dateExpr} {$direction}")),

                TextColumn::make('participant_id')
                    ->label('Cédula')
                    ->placeholder('—')
                    ->copyable()
                    ->copyMessage('Cédula copiada')
                    ->sortable()
                    ->searchable(query: fn (Builder $query, string $search) => $query->orWhereRaw('lower(coalesce(attempts.participant_id, \'\')) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('display_name')
                    ->label('Participante')
                    ->weight('semibold')
                    ->searchable(query: fn (Builder $query, string $search) => $query->orWhereRaw('lower(coalesce(attempts.participant, students.name, \'\')) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('exam_title')
                    ->label('Evaluación')
                    ->description(fn (Attempt $record) => Str::limit(trim((string) $record->exam_syllabus), 52))
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->orWhereRaw('lower(exams.title) like ?', ['%'.mb_strtolower($search).'%'])
                        ->orWhereRaw('lower(coalesce(exams.syllabus, \'\')) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('group_name')
                    ->label('Grupo')
                    ->badge()
                    ->color('info')
                    ->placeholder('Sin grupo')
                    ->sortable(),

                TextColumn::make('status_label')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (Attempt $record): string => ! empty($record->suspended_at) ? 'Suspendido' : (! empty($record->finished_at) ? 'Finalizado' : 'Pendiente'))
                    ->color(fn (string $state): string => match ($state) {
                        'Finalizado' => 'success',
                        'Suspendido' => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('score_label')
                    ->label('Calificación')
                    ->badge()
                    ->state(fn (Attempt $record): string => $record->grade !== null
                        ? $record->grade.'/100'
                        : ($record->suggested_grade !== null ? $record->suggested_grade.'/100 (IA)' : 'Pendiente'))
                    ->color(function (Attempt $record): string {
                        $score = $record->grade ?? $record->suggested_grade;
                        if ($score === null) {
                            return 'gray';
                        }

                        return $score >= 70 ? 'success' : ($score >= 50 ? 'warning' : 'danger');
                    }),

                TextColumn::make('warnings_count')
                    ->label('Avisos')
                    ->badge()
                    ->formatStateUsing(fn ($state) => ((int) $state).'/'.$maxStrikes)
                    ->color(fn ($state, Attempt $record): string => ! empty($record->suspended_at) || (int) $state >= $maxStrikes
                        ? 'danger'
                        : ((int) $state > 0 ? 'warning' : 'success')),
            ])
            ->filters([
                SelectFilter::make('group_id')
                    ->label('Grupo')
                    ->placeholder('Todos los grupos')
                    ->searchable()
                    ->options(fn () => $this->availableGroups())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('exams.group_id', (int) $data['value'])
                        : $query),

                SelectFilter::make('cedula')
                    ->label('Cédula')
                    ->placeholder('Todas las cédulas')
                    ->searchable()
                    ->options(fn () => $this->availableCedulas())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('attempts.participant_id', $data['value'])
                        : $query),

                SelectFilter::make('month')
                    ->label('Mes')
                    ->placeholder('Todos los meses')
                    ->searchable()
                    ->options(fn () => $this->availableMonths())
                    ->query(function (Builder $query, array $data) use ($tz, $dateExpr): Builder {
                        $month = $data['value'] ?? null;
                        if (! filled($month) || ! preg_match('/^\d{4}-\d{2}$/', $month)) {
                            return $query;
                        }
                        $start = Carbon::createFromFormat('Y-m', $month, $tz)->startOfMonth()->timestamp;
                        $end = Carbon::createFromFormat('Y-m', $month, $tz)->endOfMonth()->timestamp;

                        return $query->whereRaw("{$dateExpr} between ? and ?", [$start, $end]);
                    }),

                SelectFilter::make('exam_id')
                    ->label('Evaluación')
                    ->placeholder('Todas las evaluaciones')
                    ->searchable()
                    ->options(fn () => $this->availableExams())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('attempts.exam_id', (int) $data['value'])
                        : $query),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->options([
                        'finished' => 'Finalizados',
                        'suspended' => 'Suspendidos',
                        'pending' => 'Pendientes',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'suspended' => $query->whereNotNull('attempts.suspended_at'),
                            'finished' => $query->whereNotNull('attempts.finished_at')->whereNull('attempts.suspended_at'),
                            'pending' => $query->whereNull('attempts.finished_at')->whereNull('attempts.suspended_at'),
                            default => $query,
                        };
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(5)
            ->headerActions([
                Tables\Actions\Action::make('downloadReport')
                    ->label('Descargar reporte PDF')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('primary')
                    ->url(fn () => $this->reportPdfUrl()),
            ])
            ->actions([
                Tables\Actions\Action::make('review')
                    ->label('Revisar')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Attempt $record) => route('attempts.review', $record->id)),
                Tables\Actions\Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('gray')
                    ->url(fn (Attempt $record) => route('attempts.pdf', $record->id)),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Aún no hay intentos')
            ->emptyStateDescription('Cuando los participantes ingresen a tus enlaces de evaluación aparecerán aquí.');
    }

    private function library(): Practices
    {
        abort_unless(static::canAccess() && auth()->user()->can('exams.manage'), 403);

        return new Practices(auth()->user());
    }

    protected function getHeaderActions(): array
    {
        $mode = $this->workspaceMode();
        if ($mode === 'administration') {
            return [
                Action::make('createInstitution')
                    ->label('Crear institución')
                    ->icon('heroicon-o-building-library')
                    ->modalSubmitActionLabel('Crear y enviar invitación')
                    ->form([
                        TextInput::make('institution')->label('Nombre de la institución')->required()->maxLength(255)->unique('institutions', 'name'),
                        TextInput::make('name')->label('Nombre del representante')->required()->maxLength(120),
                        TextInput::make('email')->label('Correo del representante')->email()->required()->maxLength(255)->unique('users', 'email'),
                    ])
                    ->action(function (array $data): void {
                        abort_unless(auth()->user()->mayUseWorkspace('superuser'), 403);
                        $invitations = app(AccountInvitations::class);
                        $representative = DB::transaction(function () use ($data, $invitations): User {
                            $institution = DB::table('institutions')->insertGetId(['name' => $data['institution']]);
                            $generalGroupId = Group::ensureGeneralForInstitution($institution);

                            $rep = $invitations->createAccount([
                                ...$data, 'password' => Str::random(48), 'pending_activation' => true,
                            ], 'representative', $institution);
                            $rep->syncInstitutionGroups([$generalGroupId]);

                            return $rep;
                        });
                        $result = $invitations->send($representative, 'Institución creada e invitación enviada.');
                        $notification = Notification::make()->title($result['message']);
                        $result['ok'] ? $notification->success()->send() : $notification->warning()->send();
                    }),
            ];
        }

        if ($mode === 'representative') {
            if (! auth()->user()->can('teachers.manage')) {
                return [];
            }

            return [
                Action::make('inviteTeacher')
                    ->label('Invitar académico')
                    ->icon('heroicon-o-user-plus')
                    ->modalDescription('El académico recibirá un correo para crear su contraseña en las próximas 24 horas.')
                    ->modalSubmitActionLabel('Enviar invitación')
                    ->form([
                        TextInput::make('name')->label('Nombre')->required()->maxLength(120),
                        TextInput::make('email')->label('Correo')->email()->required()->maxLength(255)->unique('users', 'email'),
                        Select::make('group_ids')
                            ->label('Grupos asignados')
                            ->multiple()
                            ->searchable()
                            ->options(fn () => $this->institutionGroupOptions())
                            ->helperText('Opcional. Puedes asignar uno o varios grupos creados en la pestaña Grupos.'),
                        CheckboxList::make('modules')
                            ->label('Permisos de módulos')
                            ->options(ModulePermissions::options())
                            ->default(ModulePermissions::defaultsForAcademic())
                            ->columns(1),
                    ])
                    ->action(function (array $data): void {
                        $actor = auth()->user();
                        abort_unless($actor->mayUseWorkspace('representative'), 403);
                        $invitations = app(AccountInvitations::class);
                        $teacher = $invitations->createAccount([
                            'name' => $data['name'],
                            'email' => $data['email'],
                            'password' => Str::random(48),
                            'pending_activation' => true,
                        ], 'teacher', (int) $actor->institution_id, $data['modules'] ?? ModulePermissions::defaultsForAcademic());
                        if (! empty($data['group_ids'])) {
                            $teacher->syncInstitutionGroups($data['group_ids']);
                        }
                        $result = $invitations->send($teacher, 'Invitación enviada al académico.');
                        $notification = Notification::make()->title($result['message']);
                        $result['ok'] ? $notification->success()->send() : $notification->warning()->send();
                    }),
            ];
        }

        if (! auth()->user()->can('exams.manage') || ! auth()->user()->can(ModulePermissions::EVALUATIONS)) {
            return [];
        }

        $help = [
            'questions' => 'Una pregunta por línea, sin respuestas. ElevenLabs las leerá en este orden. Hay 60 segundos para responder cada una.',
            'rubric' => 'Indica cómo calificar las respuestas sobre 100 con base en el conocimiento del libro. Solo se muestra a quien revisa la evaluación.',
        ];
        $fields = [
            TeachingExamples::selector('exam'),
            TextInput::make('title')->label('Título de la evaluación')->helperText('Aparece al abrir el enlace público y en el historial. Incluye materia y tema.')->placeholder('Contabilidad · Partida doble')->required()->maxLength(150),
            Textarea::make('syllabus')->label('Temario')->helperText('Enumera los contenidos del libro que se evaluarán.')->placeholder('Ecuación contable, partida doble, libro diario y balance general.')->required()->maxLength(4000),
        ];
        foreach (['questions' => 'Preguntas', 'rubric' => 'Rúbrica'] as $key => $title) {
            $fields[] = Select::make($key.'_template')->label($title.' de la biblioteca')->placeholder('Escribir manualmente')->helperText('Opcional. Copia el contenido guardado al campo siguiente. Puedes adaptarlo sin cambiar el original.')->searchable()
                ->options(fn () => $this->library()->materials($key)->whereNull('parse_job')->where('body', '!=', '')->pluck('title', 'id'))
                ->dehydrated(false)->live()->afterStateUpdated(function (Set $set, $state) use ($key) {
                    $source = $state ? $this->library()->materials($key)->whereNull('parse_job')->where('id', $state)->firstOrFail() : null;
                    $set($key, $source?->body ?? '');
                    if ($key === 'questions') {
                        $set('expected', $source?->expected);
                        $set('document', $source?->document ? mb_substr((string) $source->document, 0, 32000) : null);
                        $set('book_section_ids', []);
                    }
                });
            if ($key === 'questions') {
                $fields[] = Select::make('book_section_ids')
                    ->label('Capítulos del libro para el conocimiento del agente (opcional)')
                    ->multiple()
                    ->searchable()
                    ->dehydrated(false)
                    ->options(function (Get $get): array {
                        $templateId = (int) ($get('questions_template') ?: 0);
                        if ($templateId <= 0) {
                            return [];
                        }

                        return app(BookIndexer::class)->sectionOptions($templateId);
                    })
                    ->visible(fn (Get $get): bool => filled($get('questions_template')) && app(BookIndexer::class)->sectionOptions((int) $get('questions_template')) !== [])
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                        $templateId = (int) ($get('questions_template') ?: 0);
                        if ($templateId <= 0 || empty($state)) {
                            return;
                        }
                        $slice = app(BookIndexer::class)->slice($templateId, array_map('intval', (array) $state));
                        $set('document', mb_substr($slice['text'], 0, 32000));
                    })
                    ->helperText('Recorta solo los capítulos evaluados para el RAG de ElevenLabs sin cargar todo el libro.');
            }
            $fields[] = Textarea::make($key)->label($key === 'questions' ? 'Preguntas, una por línea (máximo 30)' : $title)->helperText($help[$key])->required()->rows($key === 'questions' ? 6 : 3)->maxLength(16000);
            if ($key === 'questions') {
                $fields[] = Textarea::make('expected')->label('Respuestas esperadas para la revisión')->rows(5)->maxLength(30000)->helperText('Una solución por línea en el mismo orden que las preguntas. Usa un guion si no se especifica. Si cambias el orden, ajusta también las soluciones.');
                $fields[] = Textarea::make('document')->label('Conocimiento del agente')->rows(5)->helperText('El texto se enviará a ElevenLabs al preparar la llamada. Retira información privada y soluciones. Si se deja vacío se usará el temario.');
            }
        }

        return [Action::make('createExam')->label('Crear evaluación')->modalSubmitActionLabel('Guardar evaluación')->form($fields)->action(function (array $data) {
            $library = $this->library();
            $groupId = $library->resolveGroupId(null);
            unset($data['group_id'], $data['scenario']);
            Questionnaire::checkExpected($data['questions'], $data['expected'] ?? null);
            $data['questions'] = json_encode(Questionnaire::validate($data['questions'], 'mountedActionsData.0.questions'), JSON_THROW_ON_ERROR);
            DB::table('exams')->insert([...$data, 'group_id' => $groupId, 'institution_id' => auth()->user()->institution_id, 'user_id' => auth()->id()]);
            $this->examsVersion++;
            $this->dispatch('exams-updated');
            Notification::make()->success()->title('Evaluación creada.')->send();
        })];
    }

    public function publishAction(): Action
    {
        return Action::make('publish')->label('Generar enlace público')->form([
            TextInput::make('hours')->label('Duración en horas')->helperText('El plazo empieza al crear el enlace. Durante ese tiempo pueden entrar varias personas.')->integer()->minValue(1)->maxValue(8760)->default(24)->required(),
            Select::make('student_group_id')
                ->label('Grupo de estudiantes autorizado (opcional)')
                ->placeholder('Enlace abierto a cualquier cédula')
                ->searchable()
                ->options(fn () => $this->library()->studentGroupOptions()),
        ])->action(function (array $arguments, array $data) {
            $studentGroupId = filled($data['student_group_id'] ?? null) ? (int) $data['student_group_id'] : null;
            $this->library()->publish($arguments['id'], $data['hours'], $studentGroupId);
            $this->redirect(Links::getUrl(panel: auth()->user()->role));
        });
    }
}
