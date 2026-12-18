<?php

namespace App\Filament\Pages;

use App\Filament\Academic\Links;
use App\Models\Attempt;
use App\Models\User;
use App\Services\Practices;
use App\Services\ProctoringTracker;
use App\Services\Questionnaire;
use App\Services\TeachingExamples;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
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
            'representative' => 'Docentes',
            default => 'Evaluaciones',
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

    protected function getViewData(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        if ($user->role === 'superuser') {
            return [
                'content' => 'administration',
                'institutions' => DB::table('institutions')
                    ->leftJoin('users', function ($join) {
                        $join->on('users.institution_id', '=', 'institutions.id')->where('users.role', 'representative');
                    })
                    ->orderBy('institutions.name')
                    ->get(['institutions.name', 'users.name as representative', 'users.email', 'users.id as representative_id', 'users.pending_activation']),
            ];
        }

        $tenant = $user->institution_id;
        $institution = DB::table('institutions')->find($tenant);
        if ($user->role === 'representative' && static::class === self::class) {
            return [
                'content' => 'representative',
                'institution' => $institution,
                'teachers' => User::query()->where('institution_id', $tenant)
                    ->where('role', 'teacher')->orderBy('teacher_group')->orderBy('name')->get(),
            ];
        }

        $library = new Practices($user);

        return [
            'content' => 'dashboard',
            'institution' => $institution,
            'exams' => $user->can('exams.manage') ? $library->exams()->join('users', 'users.id', '=', 'exams.user_id')->latest('exams.id')->get(['exams.*', 'users.name']) : [],
        ];
    }

    private function attemptsBaseQuery(): Builder
    {
        /** @var User|null $user */
        $user = Filament::auth()->user();
        if (! $user || $user->role === 'superuser' || ! $user->can('attempts.review')) {
            return Attempt::query()->whereRaw('1 = 0');
        }

        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';

        return Attempt::query()
            ->join('exams', 'attempts.exam_id', '=', 'exams.id')
            ->leftJoin('students', 'attempts.student_id', '=', 'students.id')
            ->where('exams.institution_id', $user->institution_id)
            ->when($user->role === 'teacher', fn (Builder $query) => $query->where('exams.user_id', $user->id))
            ->select([
                'attempts.*',
                'exams.title as exam_title',
                'exams.scenario as exam_scenario',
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

        return DB::table('exams')
            ->where('institution_id', $user->institution_id)
            ->when($user->role === 'teacher', fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('title')
            ->pluck('title', 'id')
            ->all();
    }

    public function reportPdfUrl(): string
    {
        $params = array_filter([
            'cedula' => $this->tableFilters['cedula']['value'] ?? null,
            'month' => $this->tableFilters['month']['value'] ?? null,
            'exam_id' => $this->tableFilters['exam_id']['value'] ?? null,
            'status' => $this->tableFilters['status']['value'] ?? null,
        ], fn ($value) => filled($value) && $value !== 'all');

        return route('attempts.report.pdf', $params);
    }

    public function table(Table $table): Table
    {
        $tz = 'America/Guayaquil';
        $maxStrikes = app(ProctoringTracker::class)->maxStrikes();
        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';

        return $table
            ->heading('Intentos y reportes PDF')
            ->description('Busca o filtra por cédula, mes, escenario o estado y descarga el reporte consolidado o individual en PDF.')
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
                    ->label('Escenario / evaluación')
                    ->description(fn (Attempt $record) => Str::limit(trim((string) $record->exam_scenario), 52))
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->orWhereRaw('lower(exams.title) like ?', ['%'.mb_strtolower($search).'%'])
                        ->orWhereRaw('lower(coalesce(exams.scenario, \'\')) like ?', ['%'.mb_strtolower($search).'%'])),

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
                    ->label('Escenario / evaluación')
                    ->placeholder('Todos los escenarios')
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
            ->filtersFormColumns(4)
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
        if (auth()->user()->role === 'superuser' || ! auth()->user()->can('exams.manage') || (auth()->user()->role === 'representative' && static::class === self::class)) {
            return [];
        }
        $help = [
            'scenario' => 'Describe la situación y el objetivo que verá el participante antes de responder.',
            'questions' => 'Una pregunta por línea, sin respuestas. ElevenLabs las leerá en este orden. Hay 60 segundos para responder cada una.',
            'rubric' => 'Indica cómo calificar las respuestas sobre 100. Solo se muestra a quien revisa la evaluación.',
        ];
        $fields = [TeachingExamples::selector('exam'), TextInput::make('title')->label('Título de la evaluación')->helperText('Aparece al abrir el enlace público y en el historial. Incluye materia y tema.')->placeholder('Ciencias · El ciclo del agua')->required()->maxLength(150),
            Textarea::make('syllabus')->label('Temario')->helperText('Enumera los contenidos que se evaluarán. Usa esta guía para elegir las preguntas.')->placeholder('Evaporación, condensación y lluvia.')->required()->maxLength(4000)];
        foreach (['scenario' => 'Escenario', 'questions' => 'Preguntas', 'rubric' => 'Rúbrica'] as $key => $title) {
            $fields[] = Select::make($key.'_template')->label($title.' de la biblioteca')->placeholder('Escribir manualmente')->helperText('Opcional. Copia el contenido guardado al campo siguiente. Puedes adaptarlo sin cambiar el original.')->searchable()
                ->options(fn () => $this->library()->materials($key)->whereNull('parse_job')->where('body', '!=', '')->pluck('title', 'id'))
                ->dehydrated(false)->live()->afterStateUpdated(function (Set $set, $state) use ($key) {
                    $source = $state ? $this->library()->materials($key)->whereNull('parse_job')->where('id', $state)->firstOrFail() : null;
                    $set($key, $source?->body ?? '');
                    if ($key === 'questions') {
                        $set('expected', $source?->expected);
                        $set('document', $source?->document);
                    }
                });
            $fields[] = Textarea::make($key)->label($key === 'questions' ? 'Preguntas, una por línea (máximo 30)' : $title)->helperText($help[$key])->required()->rows($key === 'questions' ? 6 : 3)->maxLength($key === 'scenario' ? 4000 : 16000);
            if ($key === 'questions') {
                $fields[] = Textarea::make('expected')->label('Respuestas esperadas para la revisión')->rows(5)->maxLength(30000)->helperText('Una solución por línea en el mismo orden que las preguntas. Usa un guion si no se especifica. Si cambias el orden, ajusta también las soluciones.');
                $fields[] = Textarea::make('document')->label('Conocimiento del agente')->rows(5)->helperText('El texto se enviará a ElevenLabs al preparar la llamada. Retira información privada y soluciones. Si se deja vacío se usará el temario.');
            }
        }

        return [Action::make('createExam')->label('Crear evaluación')->modalSubmitActionLabel('Guardar evaluación')->form($fields)->action(function (array $data) {
            $this->library();
            Questionnaire::checkExpected($data['questions'], $data['expected'] ?? null);
            $data['questions'] = json_encode(Questionnaire::validate($data['questions'], 'mountedActionsData.0.questions'), JSON_THROW_ON_ERROR);
            DB::table('exams')->insert([...$data, 'institution_id' => auth()->user()->institution_id, 'user_id' => auth()->id()]);
        })];
    }

    public function publishAction(): Action
    {
        return Action::make('publish')->label('Generar enlace público')->form([
            TextInput::make('hours')->label('Duración en horas')->helperText('El plazo empieza al crear el enlace. Durante ese tiempo pueden entrar varias personas.')->integer()->minValue(1)->maxValue(8760)->default(24)->required(),
        ])->action(function (array $arguments, array $data) {
            $this->library()->publish($arguments['id'], $data['hours']);
            $this->redirect(Links::getUrl(panel: auth()->user()->role));
        });
    }
}
