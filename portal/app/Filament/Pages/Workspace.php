<?php

namespace App\Filament\Pages;

use App\Filament\Academic\Links;
use App\Models\User;
use App\Services\Practices;
use App\Services\Questionnaire;
use App\Services\TeachingExamples;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;

class Workspace extends Page
{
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
            'content' => 'dashboard', 'institution' => $institution,
            'exams' => $user->can('exams.manage') ? $library->exams()->join('users', 'users.id', '=', 'exams.user_id')->latest('exams.id')->get(['exams.*', 'users.name']) : [],
            'attempts' => $user->can('attempts.review') ? $library->exams()->join('attempts', 'attempts.exam_id', '=', 'exams.id')
                ->leftJoin('students', 'attempts.student_id', '=', 'students.id')
                ->latest('attempts.id')->get([
                    'attempts.*',
                    'exams.title',
                    'exams.scenario',
                    DB::raw('coalesce(attempts.participant,students.name) as name'),
                    DB::raw('coalesce(attempts.created_at,attempts.finished_at,attempts.suspended_at,attempts.verified_at,attempts.expires_at) as effective_at'),
                ]) : [],
            'reportExams' => $user->can('attempts.review') ? $library->exams()->orderBy('exams.title')->get(['exams.id', 'exams.title', 'exams.scenario']) : [],
        ];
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
