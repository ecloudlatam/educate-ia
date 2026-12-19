<?php

namespace App\Filament\Widgets;

use App\Filament\Academic\Links;
use App\Models\Exam;
use App\Models\User;
use App\Services\Practices;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;

class ExamsTable extends Component implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;

    #[On('exams-updated')]
    public function refreshExams(): void
    {
        $this->resetTable();
    }

    private function tableQuery(): Builder
    {
        /** @var User|null $user */
        $user = Filament::auth()->user() ?? auth()->user();
        if (! $user || ! $user->can('exams.manage')) {
            return Exam::query()->whereRaw('1 = 0');
        }

        return Exam::query()
            ->join('users', 'users.id', '=', 'exams.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'exams.group_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'exams'))
            ->select([
                'exams.*',
                'users.name as author_name',
                'groups.name as group_name',
                DB::raw('(select count(*) from attempts where attempts.exam_id = exams.id) as attempts_count'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Evaluaciones')
            ->description('60 segundos por pregunta · Genera enlaces públicos o ensaya la llamada antes de compartir.')
            ->query(fn (): Builder => $this->tableQuery())
            ->defaultSort('exams.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar evaluación, académico o temario…')
            ->columns([
                TextColumn::make('title')
                    ->label('Evaluación')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q
                        ->orWhereRaw('lower(exams.title) like ?', ['%'.mb_strtolower($search).'%'])
                        ->orWhereRaw('lower(coalesce(exams.syllabus, \'\')) like ?', ['%'.mb_strtolower($search).'%']))
                    ->description(fn (Exam $record) => Str::limit(trim((string) $record->syllabus), 70)),

                TextColumn::make('group_name')
                    ->label('Grupo')
                    ->badge()
                    ->color('info')
                    ->placeholder('Sin grupo')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(coalesce(groups.name, \'\')) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('author_name')
                    ->label('Académico')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(users.name) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('questions_count')
                    ->label('Preguntas')
                    ->badge()
                    ->color('primary')
                    ->state(function (Exam $record): string {
                        $count = count(json_decode((string) $record->questions, true) ?? []);

                        return $count.' '.($count === 1 ? 'pregunta' : 'preguntas');
                    }),

                TextColumn::make('attempts_count')
                    ->label('Intentos')
                    ->badge()
                    ->color('gray'),
            ])
            ->filters([
                SelectFilter::make('group_id')
                    ->label('Grupo')
                    ->placeholder('Todos los grupos')
                    ->searchable()
                    ->options(function (): array {
                        /** @var User|null $user */
                        $user = Filament::auth()->user() ?? auth()->user();

                        return $user ? (new Practices($user))->groupOptions() : [];
                    })
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('exams.group_id', (int) $data['value'])
                        : $query),
            ], layout: FiltersLayout::AboveContent)
            ->actions([
                Tables\Actions\Action::make('publish')
                    ->label('Generar enlace')
                    ->icon('heroicon-o-link')
                    ->color('primary')
                    ->form([
                        TextInput::make('hours')
                            ->label('Duración en horas')
                            ->helperText('El plazo empieza al crear el enlace. Durante ese tiempo pueden entrar varias personas.')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(8760)
                            ->default(24)
                            ->required(),
                        Select::make('student_group_id')
                            ->label('Grupo de estudiantes autorizado (opcional)')
                            ->placeholder('Enlace abierto a cualquier cédula')
                            ->searchable()
                            ->options(function (): array {
                                /** @var User|null $user */
                                $user = Filament::auth()->user() ?? auth()->user();

                                return $user ? (new Practices($user))->studentGroupOptions() : [];
                            })
                            ->helperText('Si eliges un grupo, solo podrán ingresar las cédulas registradas en esa nómina.'),
                    ])
                    ->action(function (Exam $record, array $data): void {
                        /** @var User $actor */
                        $actor = Filament::auth()->user() ?? auth()->user();
                        $studentGroupId = filled($data['student_group_id'] ?? null) ? (int) $data['student_group_id'] : null;
                        (new Practices($actor))->publish((int) $record->id, (int) $data['hours'], $studentGroupId);
                        $this->redirect(Links::getUrl(panel: $actor->role));
                    }),

                Tables\Actions\Action::make('call')
                    ->label('Probar llamada')
                    ->icon('heroicon-o-phone')
                    ->color('gray')
                    ->url(fn (Exam $record) => route('rehearsal.show', $record->id).'#llamada'),

                Tables\Actions\Action::make('simulate')
                    ->label('Simular evaluación')
                    ->icon('heroicon-o-play')
                    ->color('gray')
                    ->url(fn (Exam $record) => route('rehearsal.show', $record->id)),

                Tables\Actions\Action::make('details')
                    ->label('Detalles')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (Exam $record) => $record->title)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(function (Exam $record): HtmlString {
                        $questions = json_decode((string) $record->questions, true) ?? [];
                        $list = collect($questions)
                            ->map(fn ($q, $i) => '<p>'.($i + 1).'. '.e($q).'</p>')
                            ->implode('');

                        return new HtmlString(
                            '<div class="space-y-4 text-sm">'
                            .'<div><strong>Temario</strong><div class="mt-1" style="white-space:pre-wrap">'.e($record->syllabus).'</div></div>'
                            .'<div><strong>Preguntas</strong><div class="mt-1 space-y-1">'.$list.'</div></div>'
                            .(filled($record->expected) ? '<div><strong>Respuestas esperadas</strong><div class="mt-1" style="white-space:pre-wrap">'.e($record->expected).'</div></div>' : '')
                            .'<div><strong>Rúbrica</strong><div class="mt-1" style="white-space:pre-wrap">'.e($record->rubric).'</div></div>'
                            .'</div>'
                        );
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Aún no hay evaluaciones')
            ->emptyStateDescription('Crea una evaluación con los materiales de tu biblioteca para generar un enlace público.');
    }

    public function render()
    {
        return <<<'BLADE'
            <div>
                {{ $this->table }}
            </div>
        BLADE;
    }
}
