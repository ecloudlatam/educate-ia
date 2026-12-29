<?php

namespace App\Filament\Pages;

use App\Access\Application\ManageGroups;
use App\Filament\Academic\ApiConsumptions;
use App\Filament\Academic\Documents;
use App\Filament\Academic\Links;
use App\Filament\Academic\StudentGroups;
use App\Invitations\Application\Ports\InstitutionAccounts;
use App\Models\Attempt;
use App\Models\Institution;
use App\Models\User;
use App\Practice\Domain\GroupDenied;
use App\Services\AccountInvitations;
use App\Services\ModulePermissions;
use App\Services\Practices;
use App\Services\ProctoringTracker;
use App\Teaching\Application\BrowseWorkspace;
use App\Teaching\Application\ManageTeaching;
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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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

        $institution = app(BrowseWorkspace::class)->institution((int) $user->institution_id);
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
        return app(BrowseWorkspace::class)->attemptsBaseQuery();
    }

    private function availableMonths(): array
    {
        return app(BrowseWorkspace::class)->availableMonths();
    }

    private function availableCedulas(): array
    {
        return app(BrowseWorkspace::class)->availableCedulas();
    }

    private function availableExams(): array
    {
        return app(BrowseWorkspace::class)->availableExams();
    }

    private function availableGroups(): array
    {
        return app(BrowseWorkspace::class)->availableGroups();
    }

    private function institutionGroupOptions(): array
    {
        return app(BrowseWorkspace::class)->institutionGroupOptions();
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
            ->query(fn (): Builder => app(BrowseWorkspace::class)->institutions())
            ->defaultSort('institutions.name', 'asc')
            ->searchable()
            ->searchPlaceholder('Buscar institución, representante o correo…')
            ->columns([
                TextColumn::make('name')
                    ->label('Institución')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => app(BrowseWorkspace::class)->searchInstitution($q, $search)),

                TextColumn::make('representative_name')
                    ->label('Representante')
                    ->placeholder('Sin asignar')
                    ->searchable(query: fn (Builder $q, string $search) => app(BrowseWorkspace::class)->searchRepresentative($q, $search)),

                TextColumn::make('representative_email')
                    ->label('Correo')
                    ->placeholder('—')
                    ->copyable()
                    ->searchable(query: fn (Builder $q, string $search) => app(BrowseWorkspace::class)->searchContact($q, $search)),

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
                    ->query(fn (Builder $query, array $data) => app(BrowseWorkspace::class)->filterActivation($query, $data)),
            ], layout: FiltersLayout::AboveContent)
            ->actions([
                Tables\Actions\Action::make('resend')
                    ->label('Reenviar invitación')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('gray')
                    ->visible(fn (Institution $record) => (bool) $record->pending_activation && $record->representative_id)
                    ->action(function (Institution $record): void {
                        abort_unless(auth()->user()->mayUseWorkspace('superuser'), 403);
                        $rep = app(BrowseWorkspace::class)->pendingRepresentative($record->representative_id);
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

        return $table
            ->heading('Académicos')
            ->description('Administra grupos, permisos por módulo y reenvía invitaciones pendientes.')
            ->query(fn (): Builder => app(BrowseWorkspace::class)->teachers())
            ->defaultSort('teacher_group', 'asc')
            ->searchable()
            ->searchPlaceholder('Buscar académico, correo o grupo…')
            ->columns([
                TextColumn::make('name')
                    ->label('Académico')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => app(BrowseWorkspace::class)->searchTeacher($q, $search)),

                TextColumn::make('email')
                    ->label('Correo')
                    ->copyable()
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => app(BrowseWorkspace::class)->searchEmail($q, $search)),

                TextColumn::make('assigned_groups')
                    ->label('Grupos')
                    ->badge()
                    ->color('info')
                    ->state(function (User $record): array {
                        $names = array_values(app(BrowseWorkspace::class)->memberships($record->id));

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
                    ->query(fn (Builder $query, array $data) => app(BrowseWorkspace::class)->filterMembership($query, $data)),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->options([
                        'active' => 'Activos',
                        'pending' => 'Invitación pendiente',
                    ])
                    ->query(fn (Builder $query, array $data) => app(BrowseWorkspace::class)->filterTeacherStatus($query, $data)),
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
                    ->fillForm(fn (User $record) => ['group_ids' => array_keys(app(BrowseWorkspace::class)->memberships($record->id))])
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
                        app(ManageGroups::class)->assign($record->id, $data['group_ids'] ?? []);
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

        return $table
            ->heading('Llamadas y resultados')
            ->recordUrl(fn (Attempt $record) => route('attempts.review', $record->id))
            ->description('Abre un intento para comparar las respuestas con las esperadas, leer las observaciones de la IA y confirmar la nota.')
            ->query(fn (): Builder => $this->attemptsBaseQuery())
            ->defaultSort('attempts.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar por nombre, cédula o evaluación…')
            ->columns([
                TextColumn::make('effective_at')
                    ->label('Fecha (EC)')
                    ->formatStateUsing(fn ($state) => $state ? now()->setTimestamp((int) $state)->timezone($tz)->format('d/m/Y H:i') : '—')
                    ->sortable(query: fn (Builder $query, string $direction) => app(BrowseWorkspace::class)->sortAttemptDate($query, $direction)),

                TextColumn::make('participant_id')
                    ->label('Cédula')
                    ->placeholder('—')
                    ->copyable()
                    ->copyMessage('Cédula copiada')
                    ->sortable()
                    ->searchable(query: fn (Builder $query, string $search) => app(BrowseWorkspace::class)->searchIdentification($query, $search)),

                TextColumn::make('display_name')
                    ->label('Participante')
                    ->weight('semibold')
                    ->searchable(query: fn (Builder $query, string $search) => app(BrowseWorkspace::class)->searchParticipant($query, $search)),

                TextColumn::make('exam_title')
                    ->label('Evaluación')
                    ->description(fn (Attempt $record) => Str::limit(trim((string) $record->exam_syllabus), 52))
                    ->searchable(query: fn (Builder $query, string $search) => app(BrowseWorkspace::class)->searchExam($query, $search)),

                TextColumn::make('group_name')
                    ->label('Grupo')
                    ->badge()
                    ->color('info')
                    ->placeholder('Sin grupo')
                    ->sortable(),

                TextColumn::make('calls_count')
                    ->label('Llamadas')
                    ->description(fn (Attempt $record) => $record->answers_count.($record->answers_count == 1 ? ' respuesta' : ' respuestas')),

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
                    ->label('Nota')
                    ->description(fn (Attempt $record) => $record->grade !== null ? 'Definitiva' : null)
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
                    ->toggleable(isToggledHiddenByDefault: true)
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
                    ->query(fn (Builder $query, array $data) => app(BrowseWorkspace::class)->filterGroup($query, $data)),

                SelectFilter::make('cedula')
                    ->label('Cédula')
                    ->placeholder('Todas las cédulas')
                    ->searchable()
                    ->options(fn () => $this->availableCedulas())
                    ->query(fn (Builder $query, array $data) => app(BrowseWorkspace::class)->filterParticipant($query, $data)),

                SelectFilter::make('month')
                    ->label('Mes')
                    ->placeholder('Todos los meses')
                    ->searchable()
                    ->options(fn () => $this->availableMonths())
                    ->query(fn (Builder $query, array $data) => app(BrowseWorkspace::class)->filterMonth($query, $data)),

                SelectFilter::make('exam_id')
                    ->label('Evaluación')
                    ->placeholder('Todas las evaluaciones')
                    ->searchable()
                    ->options(fn () => $this->availableExams())
                    ->query(fn (Builder $query, array $data) => app(BrowseWorkspace::class)->filterExam($query, $data)),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->options([
                        'finished' => 'Finalizados',
                        'suspended' => 'Suspendidos',
                        'pending' => 'Pendientes',
                    ])
                    ->query(fn (Builder $query, array $data) => app(BrowseWorkspace::class)->filterAttemptStatus($query, $data)),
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
                    ->label('Ver resultado')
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
                        $representative = app(InstitutionAccounts::class)->representative($data);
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
                        abort_unless($actor->mayUseWorkspace('representative') && $actor->can('teachers.manage'), 403);
                        $result = app(ManageGroups::class)->invite($data, 'Invitación enviada al académico.');
                        $notification = Notification::make()->title($result['message']);
                        $result['ok'] ? $notification->success()->send() : $notification->warning()->send();
                    }),
            ];
        }

        if (! auth()->user()->can('exams.manage') || ! auth()->user()->can(ModulePermissions::EVALUATIONS)) {
            return [];
        }

        $fields = [
            Select::make('questions_template')->label('Cuestionario virtual para la llamada')
                ->helperText('Elige un cuestionario creado en el Generador de preguntas. La persona escuchará solo las preguntas.')
                ->options(fn () => app(BrowseWorkspace::class)->templates())
                ->searchable()->required()->live()
                ->in(fn () => array_keys(app(BrowseWorkspace::class)->templates()))
                ->afterStateUpdated(function (Set $set, Get $get, $state): void {
                    $source = $state ? app(BrowseWorkspace::class)->template((int) $state) : null;
                    if (blank($get('title'))) {
                        $set('title', $source?->title);
                    }
                    $set('questions', $source?->body);
                    $set('expected', $source?->expected);
                }),
            TextInput::make('title')->label('Título de la evaluación')->required()->maxLength(150),
            Textarea::make('syllabus')->label('Temario')->required()->maxLength(4000),
            Textarea::make('questions')->label('Preguntas de la llamada')->disabled()->rows(5),
            Textarea::make('expected')->label('Respuestas esperadas para la revisión')->disabled()->rows(5),
            Select::make('rubric_template')->label('Rúbrica de la biblioteca')->searchable()
                ->options(fn () => app(BrowseWorkspace::class)->rubrics())
                ->dehydrated(false)->live()->afterStateUpdated(fn (Set $set, $state) => $set('rubric',
                    $state ? app(BrowseWorkspace::class)->rubric((int) $state) : '')),
            Textarea::make('rubric')->label('Rúbrica')->required()->rows(3)->maxLength(16000),
        ];

        return [Action::make('createExam')->label('Crear evaluación')->modalSubmitActionLabel('Guardar evaluación')->form($fields)->fillForm(function (array $arguments): array {
            if (empty($arguments['questionnaire'])) {
                return [];
            }
            $source = app(BrowseWorkspace::class)->template((int) $arguments['questionnaire']);
            abort_unless($source, 404);

            return [
                'title' => $source->title,
                'questions_template' => $source->id,
                'questions' => $source->body,
                'expected' => $source->expected,
            ];
        })->action(function (array $data) {
            $actor = auth()->user();
            abort_unless($actor->can('exams.manage') && $actor->can(ModulePermissions::EVALUATIONS), 403);
            try {
                abort_unless(app(ManageTeaching::class)->createExam($actor, $data, null), 404);
            } catch (GroupDenied $error) {
                abort(403, $error->getMessage());
            } catch (\DomainException|\UnexpectedValueException $error) {
                throw ValidationException::withMessages(['mountedActionsData.0.questions_template' => $error->getMessage()]);
            }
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
