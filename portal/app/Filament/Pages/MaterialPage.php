<?php

namespace App\Filament\Pages;

use App\Models\Material;
use App\Services\Questionnaire;
use App\Services\TeachingExamples;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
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
use Illuminate\Validation\ValidationException;

abstract class MaterialPage extends AcademicPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationGroup = 'Biblioteca';

    protected static string $view = 'filament.materials';

    protected function records()
    {
        return $this->library()->materials(static::KIND);
    }

    protected function getViewData(): array
    {
        return ['documents' => static::KIND === 'questions'];
    }

    private function tableQuery(): Builder
    {
        $user = auth()->user();

        return Material::query()
            ->join('users', 'users.id', '=', 'materials.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'materials.group_id')
            ->tap(fn (Builder $q) => \App\Services\Practices::applyScope($q, $user, 'materials'))
            ->where('materials.kind', static::KIND)
            ->select(['materials.*', 'users.name as author_name', 'groups.name as group_name']);
    }

    public function table(Table $table): Table
    {
        $tz = 'America/Guayaquil';
        $isDocuments = static::KIND === 'questions';

        return $table
            ->query(fn (): Builder => $this->tableQuery())
            ->defaultSort('materials.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar por título, autor o contenido…')
            ->poll(fn () => $isDocuments && $this->tableQuery()->whereNotNull('materials.parse_job')->exists() ? '8s' : null)
            ->columns([
                TextColumn::make('title')
                    ->label('Nombre')
                    ->weight('semibold')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(materials.title) like ?', ['%'.mb_strtolower($search).'%']))
                    ->description(fn (Material $record) => $record->parse_job
                        ? 'Procesando extracción en LlamaCloud…'
                        : Str::limit(trim((string) ($record->body ?: 'Sin contenido')), 90)),

                TextColumn::make('group_name')
                    ->label('Grupo')
                    ->badge()
                    ->color('info')
                    ->placeholder('Sin grupo')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(coalesce(groups.name, \'\')) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('author_name')
                    ->label('Autor')
                    ->sortable()
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(users.name) like ?', ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('summary_badge')
                    ->label($isDocuments ? 'Estado / Preguntas' : 'Estado')
                    ->badge()
                    ->state(function (Material $record) use ($isDocuments): string {
                        if ($record->parse_job) {
                            return 'Procesando…';
                        }
                        if (! $isDocuments) {
                            return 'Listo';
                        }
                        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $record->body))));

                        return count($lines).' '.(count($lines) === 1 ? 'pregunta' : 'preguntas');
                    })
                    ->color(fn (Material $record): string => $record->parse_job ? 'warning' : 'success'),

                TextColumn::make('updated_at')
                    ->label('Actualizado (EC)')
                    ->sortable()
                    ->formatStateUsing(fn ($state) => $state ? \Carbon\Carbon::parse($state, 'UTC')->timezone($tz)->format('d/m/Y H:i') : '—'),
            ])
            ->filters([
                SelectFilter::make('group_id')
                    ->label('Grupo')
                    ->placeholder('Todos los grupos')
                    ->searchable()
                    ->options(fn () => $this->library()->groupOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('materials.group_id', (int) $data['value'])
                        : $query),
            ], layout: FiltersLayout::AboveContent)
            ->actions([
                Tables\Actions\Action::make('view')
                    ->label('Ver')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (Material $record) => $record->title)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (Material $record) => new HtmlString(
                        '<div class="space-y-3 text-sm">'
                        .'<div style="white-space:pre-wrap">'.e($record->body ?: 'Sin contenido registrado.').'</div>'
                        .($isDocuments && filled($record->expected)
                            ? '<div class="pt-3 border-t border-gray-200 dark:border-gray-700"><strong>Respuestas esperadas</strong><div class="mt-1" style="white-space:pre-wrap">'.e($record->expected).'</div></div>'
                            : '')
                        .'</div>'
                    )),

                Tables\Actions\Action::make('refresh')
                    ->label('Consultar extracción')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (Material $record) => $isDocuments && filled($record->parse_job))
                    ->action(fn (Material $record) => $this->refreshDocument((int) $record->id)),

                Tables\Actions\Action::make('edit')
                    ->label('Editar')
                    ->icon('heroicon-o-pencil-square')
                    ->form($this->fields())
                    ->fillForm(fn (Material $record) => [
                        'group_id' => $record->group_id,
                        'document' => $record->document,
                        'expected' => $record->expected,
                        ...($record->details ? json_decode($record->details, true) : ['title' => $record->title, 'body' => $record->body]),
                    ])
                    ->action(function (Material $record, array $data): void {
                        $this->records()->where('materials.id', $record->id)->update([
                            ...$this->prepare($data),
                            'parse_job' => null,
                            'updated_at' => now(),
                        ]);
                        Notification::make()->success()->title('Cambios guardados.')->send();
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Todavía no hay elementos')
            ->emptyStateDescription('Usa las acciones de arriba para crear el primer elemento de tu biblioteca.');
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('create')->label(static::LABEL)->modalSubmitActionLabel('Guardar')->form([TeachingExamples::selector(static::KIND), ...$this->fields()])->action(fn (array $data) => $this->saveMaterial($this->prepare($data))),
            Action::make('upload')->label('Extraer de documento')->visible(static::KIND === 'questions')->form([
                TextInput::make('title')->label('Nombre del cuestionario')->helperText('Usa un nombre que puedas reconocer cuando elijas las preguntas de una evaluación.')->required()->maxLength(150),
                FileUpload::make('file')->label('TXT, PDF o DOCX')->helperText('Los PDF y DOCX se procesan en LlamaCloud. El texto se conserva como fuente para el agente. Revisa las preguntas y soluciones antes de publicar.')->acceptedFileTypes(['text/plain', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'])->required()->maxSize(10240)->storeFiles(false),
            ])->action(function (array $data) {
                abort_unless(static::KIND === 'questions', 403);
                $this->library();
                try {
                    $result = app(Questionnaire::class)->upload($data['file']);
                } catch (\Throwable) {
                    Notification::make()->danger()->title('No se pudo procesar el archivo. Comprueba el formato y la configuración de LlamaCloud.')->send();

                    return;
                }
                $this->saveMaterial(['title' => $data['title'], ...$result]);
            })];
    }

    private function fields(): array
    {
        [$noun,$help,$hint] = match (static::KIND) {
            'scenario' => ['del escenario', 'Describe la situación, el rol del participante y el problema que deberá resolver. Este texto se muestra al iniciar la práctica.', 'Trabajas en soporte y recibes una llamada por un pedido retrasado.'],
            'rubric' => ['de la rúbrica', 'Explica qué evidencia debe buscar quien califica. Puedes escribir toda la guía aquí o desglosar los puntos debajo.', 'Valora la precisión del procedimiento y la claridad de la respuesta.'],
            'questions' => ['del cuestionario', 'Escribe una pregunta por línea, en el orden de la llamada. Cada turno dura 60 segundos. Omite las respuestas.', '¿Cómo verificarías el resultado?'],
        };
        $groupOptions = $this->library()->groupOptions();
        $defaultGroupId = auth()->user()->role === 'teacher' && count($groupOptions) === 1
            ? (int) array_key_first($groupOptions)
            : null;
        $fields = [
            TextInput::make('title')->label('Nombre '.$noun)->helperText('Este nombre aparece en la biblioteca al preparar una evaluación. Incluye la materia y el tema.')->placeholder('Contabilidad · Partida doble')->required()->maxLength(150),
            Select::make('group_id')
                ->label('Grupo')
                ->placeholder('Personal / sin grupo')
                ->searchable()
                ->options($groupOptions)
                ->default($defaultGroupId)
                ->visible($groupOptions !== [])
                ->helperText('Los materiales asignados a un grupo se comparten con todos sus miembros.'),
            Textarea::make('body')->label(static::FIELD)->helperText($help)->placeholder($hint)->required()->rows(5)->maxLength(static::KIND === 'scenario' ? 3400 : 16000),
        ];
        if (static::KIND === 'questions') {
            $fields[] = Textarea::make('expected')->label('Respuestas esperadas')->helperText('Una por línea, en el mismo orden. Usa un guion si falta la solución. La guía solo se utiliza al calificar.')->rows(6)->maxLength(30000);
            $fields[] = Textarea::make('document')->label('Documento de referencia')->helperText('Texto para la base de conocimiento de ElevenLabs. Revisa y retira datos personales o soluciones que no deba consultar el agente.')->rows(7);
        }
        if (static::KIND === 'scenario') {
            $fields[] = Textarea::make('goal')->label('Objetivo de la práctica')->helperText('Indica qué debe demostrar la persona al terminar. El objetivo se muestra junto al contexto.')->placeholder('Calcular el precio final y explicar cada paso.')->rows(2)->maxLength(500);
        }
        if (static::KIND === 'rubric') {
            $fields[] = Repeater::make('criteria')->label('Distribución de puntos')->defaultItems(0)->maxItems(15)
                ->helperText('Si desglosas la nota, los criterios deben sumar 100 puntos.')->addActionLabel('Añadir criterio')->columns(3)
                ->schema([
                    Textarea::make('description')->label('Criterio observable')->helperText('Describe qué debe incluir la respuesta para obtener el puntaje completo.')->placeholder('Justifica el descuento aplicado.')->columnSpan(2)->required()->maxLength(500)->rows(2),
                    TextInput::make('points')->label('Puntos')->helperText('Máximo para este criterio sobre 100.')->integer()->minValue(1)->maxValue(100)->required(),
                ]);
        }

        return $fields;
    }

    private function prepare(array $data): array
    {
        if (! empty($data['criteria']) && collect($data['criteria'])->sum('points') != 100) {
            throw ValidationException::withMessages(['mountedActionsData.0.criteria' => 'Ajusta los puntos para que sumen 100.']);
        }
        $extra = [];
        if (static::KIND === 'questions') {
            Questionnaire::checkExpected($data['body'], $data['expected'] ?? null);
            $extra = ['document' => $data['document'] ?? null, 'expected' => $data['expected'] ?? null];
            unset($data['document'],$data['expected']);
        }
        $body = TeachingExamples::content($data);
        if (mb_strlen($body) > 16000) {
            throw ValidationException::withMessages(['mountedActionsData.0.body' => 'Reduce el contenido total a 16 000 caracteres.']);
        }

        $groupId = $this->library()->resolveGroupId($data['group_id'] ?? null);
        unset($data['group_id']);

        return [...$extra, 'group_id' => $groupId, 'title' => $data['title'], 'body' => $body, 'details' => json_encode($data, JSON_THROW_ON_ERROR)];
    }

    private function saveMaterial(array $data): void
    {
        $library = $this->library();
        $groupId = array_key_exists('group_id', $data) ? $data['group_id'] : $library->resolveGroupId(null);
        DB::table('materials')->insert([
            ...$data,
            'group_id' => $groupId,
            'institution_id' => auth()->user()->institution_id,
            'user_id' => auth()->id(),
            'kind' => static::KIND,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function editAction(): Action
    {
        return Action::make('edit')->label('Editar')->form($this->fields())
            ->fillForm(function (array $arguments) {
                $row = $this->records()->where('id', $arguments['id'])->firstOrFail();

                return ['document' => $row->document, 'expected' => $row->expected, ...($row->details ? json_decode($row->details, true) : ['title' => $row->title, 'body' => $row->body])];
            })
            ->action(fn (array $arguments, array $data) => $this->records()->where('id', $arguments['id'])->update([...$this->prepare($data), 'parse_job' => null, 'updated_at' => now()]));
    }

    public function refreshDocument(int $id): void
    {
        abort_unless(static::KIND === 'questions', 403);
        $record = $this->records()->whereNotNull('parse_job')->where('id', $id)->firstOrFail();
        try {
            $result = app(Questionnaire::class)->result($record->parse_job);
        } catch (\Throwable) {
            $this->records()->where('id', $id)->where('parse_job', $record->parse_job)->update(['updated_at' => now()]);
            Notification::make()->danger()->title('Extracción fallida. Reintenta o edita las preguntas manualmente.')->send();

            return;
        }
        if ($result === null) {
            return;
        }
        $this->records()->where('id', $id)->where('parse_job', $record->parse_job)->update([...$result, 'parse_job' => null, 'updated_at' => now()]);
    }
}
