<?php

namespace App\Filament\Pages;

use App\Models\Material;
use App\Services\BookIndexer;
use App\Services\Practices;
use App\Services\QuestionGraph;
use App\Services\Questionnaire;
use App\Services\TeachingExamples;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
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
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'materials'))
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
                    ->description(function (Material $record) use ($isDocuments): string {
                        if ($record->parse_job) {
                            return 'Procesando extracción en LlamaCloud…';
                        }
                        if ($isDocuments && ($record->page_count > 0 || $record->images_count > 0)) {
                            $meta = [];
                            if ($record->page_count > 0) {
                                $meta[] = $record->page_count.' págs.';
                            }
                            if ($record->images_count > 0) {
                                $meta[] = $record->images_count.' imgs.';
                            }
                            $preview = Str::limit(trim((string) ($record->body ?: 'Libro indexado listo para grafo IA')), 65);

                            return implode(' · ', $meta).' — '.$preview;
                        }

                        return Str::limit(trim((string) ($record->body ?: 'Sin contenido')), 90);
                    }),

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
                        if ($lines === [] && $record->page_count > 0) {
                            return $record->page_count.' págs. indexadas';
                        }

                        return count($lines).' '.(count($lines) === 1 ? 'pregunta' : 'preguntas');
                    })
                    ->color(fn (Material $record): string => $record->parse_job ? 'warning' : 'success'),

                TextColumn::make('updated_at')
                    ->label('Actualizado (EC)')
                    ->sortable()
                    ->formatStateUsing(fn ($state) => $state ? Carbon::parse($state, 'UTC')->timezone($tz)->format('d/m/Y H:i') : '—'),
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
                    ->modalWidth('4xl')
                    ->modalHeading(fn (Material $record) => $record->title)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (Material $record) => $this->renderMaterialModal($record, $isDocuments)),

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
                        'document' => $record->document ? mb_substr((string) $record->document, 0, 32000) : null,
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

    private function renderMaterialModal(Material $record, bool $isDocuments): HtmlString
    {
        $html = '<div class="space-y-4 text-sm">';
        $html .= '<div style="white-space:pre-wrap">'.e($record->body ?: 'Documento indexado sin preguntas directas. Usa «Generar preguntas con grafo IA» arriba para crear cuestionarios por capítulo.').'</div>';

        if ($isDocuments && filled($record->expected)) {
            $html .= '<div class="pt-3 border-t border-gray-200 dark:border-gray-700">'
                .'<strong>Respuestas esperadas</strong>'
                .'<div class="mt-1" style="white-space:pre-wrap">'.e($record->expected).'</div>'
                .'</div>';
        }

        if ($isDocuments) {
            $details = $record->details ? (json_decode((string) $record->details, true) ?: []) : [];
            $graphItems = is_array($details['graph_items'] ?? null) ? $details['graph_items'] : [];
            $visualItems = array_values(array_filter($graphItems, fn (array $item): bool => ! empty($item['image_options'])));

            if ($visualItems !== []) {
                $html .= '<div class="pt-3 border-t border-gray-200 dark:border-gray-700">'
                    .'<strong>Preguntas visuales con figuras originales del libro</strong><div class="mt-2 space-y-3">';
                foreach ($visualItems as $item) {
                    $html .= '<div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">'
                        .'<div class="font-medium">'.e((string) ($item['compiled_question'] ?? '')).'</div>'
                        .'<div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">';
                    foreach ($item['image_options'] as $opt) {
                        $url = route('library.image', ['image' => (int) $opt['image_id']]);
                        $mark = ! empty($opt['marked_x']) ? '[X]' : '[ ]';
                        $borderClass = ! empty($opt['marked_x'])
                            ? 'border-teal-600 ring-2 ring-teal-500/30'
                            : 'border-gray-200 dark:border-gray-700';
                        $html .= '<div class="rounded border p-2 text-xs '.$borderClass.'">'
                            .'<img src="'.e($url).'" alt="'.e((string) $opt['filename']).'" class="mb-1 h-24 w-full object-contain rounded bg-gray-50" />'
                            .'<div class="font-semibold">'.e($mark.' '.$opt['slot']).' · pág. '.(int) $opt['page_number'].'</div>'
                            .'</div>';
                    }
                    $html .= '</div></div>';
                }
                $html .= '</div></div>';
            }

            $sections = DB::table('book_sections')
                ->where('material_id', $record->id)
                ->orderBy('position')
                ->limit(40)
                ->get();
            if ($sections->isNotEmpty()) {
                $html .= '<div class="pt-3 border-t border-gray-200 dark:border-gray-700">'
                    .'<strong>Índice jerárquico detectado (PageIndex)</strong>'
                    .'<ul class="mt-1 space-y-1 text-xs text-gray-600 dark:text-gray-300">';
                foreach ($sections as $sec) {
                    $indent = $sec->level > 1 ? 'pl-4' : 'font-semibold';
                    $html .= '<li class="'.$indent.'">'.e($sec->title).' (págs. '.(int) $sec->page_start.'–'.(int) $sec->page_end.' · ~'.(int) $sec->token_estimate.' tokens)</li>';
                }
                $html .= '</ul></div>';
            }

            $images = DB::table('book_images')
                ->where('material_id', $record->id)
                ->orderBy('page_number')
                ->limit(16)
                ->get();
            if ($images->isNotEmpty()) {
                $html .= '<div class="pt-3 border-t border-gray-200 dark:border-gray-700">'
                    .'<strong>Figuras extraídas del documento por LlamaParse ('.(int) $record->images_count.')</strong>'
                    .'<div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">';
                foreach ($images as $img) {
                    $url = route('library.image', ['image' => $img->id]);
                    $html .= '<div class="rounded border border-gray-200 p-2 text-xs dark:border-gray-700">'
                        .'<img src="'.e($url).'" alt="'.e($img->filename).'" class="mb-1 h-24 w-full object-contain rounded bg-gray-50" />'
                        .'<div class="truncate font-medium">Pág. '.(int) $img->page_number.' · '.e($img->filename).'</div>'
                        .'</div>';
                }
                $html .= '</div></div>';
            }
        }

        $html .= '</div>';

        return new HtmlString($html);
    }

    protected function getHeaderActions(): array
    {
        $groupOptions = $this->library()->groupOptions();
        $defaultGroupId = auth()->user()->role === 'teacher' && count($groupOptions) === 1
            ? (int) array_key_first($groupOptions)
            : null;

        return [
            Action::make('create')
                ->label(static::LABEL)
                ->modalSubmitActionLabel('Guardar')
                ->form([TeachingExamples::selector(static::KIND), ...$this->fields()])
                ->action(fn (array $data) => $this->saveMaterial($this->prepare($data))),

            Action::make('upload')
                ->label('Extraer de documento')
                ->icon('heroicon-o-arrow-up-tray')
                ->visible(static::KIND === 'questions')
                ->form([
                    TextInput::make('title')
                        ->label('Nombre del libro o cuestionario')
                        ->helperText('Usa un nombre identificable (ej. Biología General · Edición 2026) para elegir capítulos o generar preguntas.')
                        ->required()
                        ->maxLength(150),
                    Select::make('group_id')
                        ->label('Grupo')
                        ->placeholder('Personal / sin grupo')
                        ->searchable()
                        ->options($groupOptions)
                        ->default($defaultGroupId)
                        ->visible($groupOptions !== []),
                    Select::make('tier')
                        ->label('Modo de extracción LlamaParse')
                        ->options([
                            'cost_effective' => 'Económico con tablas (3 créd./pág. · recomendado para libros de 300–1 200 págs.)',
                            'agentic' => 'Agéntico avanzado (10 créd./pág. · escaneos complejos o ecuaciones densas)',
                            'fast' => 'Texto rápido (1 créd./pág. · sin modelo visual)',
                        ])
                        ->default((string) config('exam.llama_tier', 'cost_effective'))
                        ->required(),
                    Checkbox::make('extract_images')
                        ->label('Extraer figuras y diagramas originales del PDF (para preguntas con imágenes)')
                        ->default(true),
                    FileUpload::make('file')
                        ->label('TXT, PDF o DOCX (hasta 150 MB)')
                        ->helperText('Los PDF y DOCX se indexan por capítulos y páginas en LlamaCloud sin bloquear tu sesión.')
                        ->acceptedFileTypes([
                            'text/plain',
                            'application/pdf',
                            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                        ])
                        ->required()
                        ->maxSize(153600)
                        ->storeFiles(false),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::KIND === 'questions', 403);
                    $library = $this->library();
                    $groupId = $library->resolveGroupId($data['group_id'] ?? null);
                    try {
                        $result = app(Questionnaire::class)->upload($data['file'], [
                            'tier' => $data['tier'] ?? 'cost_effective',
                            'extract_images' => (bool) ($data['extract_images'] ?? true),
                            'group_id' => $groupId,
                        ]);
                    } catch (\Throwable) {
                        Notification::make()->danger()->title('No se pudo procesar el archivo. Comprueba el formato y la configuración de LlamaCloud.')->send();

                        return;
                    }
                    $id = $this->saveMaterial([
                        'title' => $data['title'],
                        'group_id' => $groupId,
                        ...$result,
                    ]);
                    if (empty($result['parse_job']) && ! empty($result['document'])) {
                        app(BookIndexer::class)->indexPlainText($id, (string) $result['document']);
                    }
                    Notification::make()->success()->title('Documento registrado en la biblioteca.')->send();
                }),

            Action::make('generateGraph')
                ->label('Generar preguntas con grafo IA')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->modalWidth('3xl')
                ->modalHeading('Orquestador de preguntas por capítulos (PageIndex + Gemini)')
                ->modalDescription('Selecciona el libro o documento indexado, acota los capítulos o rango de páginas del parcial y marca los nodos de tipos de pregunta que deseas ejecutar.')
                ->modalSubmitActionLabel('Ejecutar grafo')
                ->visible(static::KIND === 'questions')
                ->form([
                    Select::make('source_material_id')
                        ->label('Libro o documento fuente')
                        ->options(fn () => $this->records()
                            ->whereNull('parse_job')
                            ->orderByDesc('id')
                            ->pluck('title', 'id')
                            ->all())
                        ->searchable()
                        ->required()
                        ->live(),

                    Select::make('section_ids')
                        ->label('Capítulos / secciones del índice (PageIndex · 0 tokens)')
                        ->multiple()
                        ->searchable()
                        ->placeholder('Todo el documento o usar rango manual de páginas debajo')
                        ->options(fn (Get $get): array => filled($get('source_material_id'))
                            ? app(BookIndexer::class)->sectionOptions((int) $get('source_material_id'))
                            : [])
                        ->helperText('Elige p. ej. Capítulo 1 y Capítulo 2 para recortar solo esas páginas en SQL antes de invocar Gemini.'),

                    Grid::make(3)->schema([
                        TextInput::make('page_start')
                            ->label('Página inicial (opcional)')
                            ->integer()
                            ->minValue(1)
                            ->placeholder('Ej. 12'),
                        TextInput::make('page_end')
                            ->label('Página final (opcional)')
                            ->integer()
                            ->minValue(1)
                            ->placeholder('Ej. 48'),
                        TextInput::make('questions_per_type')
                            ->label('Preguntas por cada nodo')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(10)
                            ->default(2)
                            ->required(),
                    ]),

                    TextInput::make('title')
                        ->label('Nombre del cuestionario resultante')
                        ->placeholder('Parcial 1 · Capítulos 1 al 2')
                        ->required()
                        ->maxLength(150),

                    Select::make('group_id')
                        ->label('Grupo')
                        ->placeholder('Personal / sin grupo')
                        ->searchable()
                        ->options($groupOptions)
                        ->default($defaultGroupId)
                        ->visible($groupOptions !== []),

                    CheckboxList::make('question_types')
                        ->label('Nodos del grafo a ejecutar (uno por tipo de pregunta)')
                        ->options(QuestionGraph::QUESTION_TYPES)
                        ->default(['multiple_choice', 'open_ended', 'true_false'])
                        ->columns(2)
                        ->required()
                        ->helperText('El nodo de imágenes utiliza únicamente diagramas reales extraídos del PDF en las páginas elegidas.'),

                    Checkbox::make('create_scenario')
                        ->label('Generar también un escenario práctico en Biblioteca con estos mismos capítulos')
                        ->default(true),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::KIND === 'questions', 403);
                    $library = $this->library();
                    $sourceId = (int) $data['source_material_id'];
                    abort_unless($this->records()->where('materials.id', $sourceId)->exists(), 404);
                    $groupId = $library->resolveGroupId($data['group_id'] ?? null);

                    try {
                        $summary = app(QuestionGraph::class)->run([
                            'source_material_id' => $sourceId,
                            'title' => $data['title'],
                            'group_id' => $groupId,
                            'institution_id' => (int) auth()->user()->institution_id,
                            'user_id' => (int) auth()->id(),
                            'section_ids' => $data['section_ids'] ?? [],
                            'page_start' => $data['page_start'] ?? null,
                            'page_end' => $data['page_end'] ?? null,
                            'question_types' => $data['question_types'] ?? [],
                            'questions_per_type' => (int) ($data['questions_per_type'] ?? 2),
                            'create_scenario' => (bool) ($data['create_scenario'] ?? false),
                        ]);
                    } catch (\Throwable $error) {
                        Notification::make()
                            ->danger()
                            ->title('No se pudo completar el grafo IA')
                            ->body($error->getMessage())
                            ->send();

                        return;
                    }

                    $extra = $summary['scenario_material_id'] ? ' También se creó el escenario en Biblioteca.' : '';
                    $traceNote = ! empty($summary['langsmith_run_id'])
                        ? ' LangSmith Run: '.$summary['langsmith_run_id'].'.'
                        : '';
                    Notification::make()
                        ->success()
                        ->title("LangGraph completado: {$summary['questions_count']} preguntas ({$summary['total_tokens']} tokens).")
                        ->body('Ya puedes usarlo para crear escenarios y evaluaciones.'.$extra.$traceNote)
                        ->send();
                }),
        ];
    }

    private function fields(): array
    {
        [$noun, $help, $hint] = match (static::KIND) {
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
            unset($data['document'], $data['expected']);
        }
        $body = TeachingExamples::content($data);
        if (mb_strlen($body) > 16000) {
            throw ValidationException::withMessages(['mountedActionsData.0.body' => 'Reduce el contenido total a 16 000 caracteres.']);
        }

        $groupId = $this->library()->resolveGroupId($data['group_id'] ?? null);
        unset($data['group_id']);

        return [...$extra, 'group_id' => $groupId, 'title' => $data['title'], 'body' => $body, 'details' => json_encode($data, JSON_THROW_ON_ERROR)];
    }

    private function saveMaterial(array $data): int
    {
        $library = $this->library();
        $groupId = array_key_exists('group_id', $data) ? $data['group_id'] : $library->resolveGroupId(null);

        return (int) DB::table('materials')->insertGetId([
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

                return [
                    'document' => $row->document ? mb_substr((string) $row->document, 0, 32000) : null,
                    'expected' => $row->expected,
                    ...($row->details ? json_decode($row->details, true) : ['title' => $row->title, 'body' => $row->body]),
                ];
            })
            ->action(fn (array $arguments, array $data) => $this->records()->where('id', $arguments['id'])->update([...$this->prepare($data), 'parse_job' => null, 'updated_at' => now()]));
    }

    public function refreshDocument(int $id): void
    {
        abort_unless(static::KIND === 'questions', 403);
        $record = $this->records()->whereNotNull('parse_job')->where('id', $id)->firstOrFail();
        try {
            $result = app(Questionnaire::class)->result($record->parse_job, $record);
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
