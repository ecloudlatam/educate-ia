<?php

namespace App\Filament\Pages;

use App\Jobs\UploadDocumentToMineru;
use App\Models\Material;
use App\Services\BookIndexer;
use App\Services\DocumentIngestion;
use App\Services\ModulePermissions;
use App\Services\Practices;
use App\Services\QuestionGraph;
use App\Services\Questionnaire;
use App\Services\QuestionnaireFormatter;
use App\Services\TeachingExamples;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

abstract class MaterialPage extends AcademicPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationGroup = 'Biblioteca';

    protected static string $view = 'filament.materials';

    protected const MODE = 'rubric';

    public static function canAccess(): bool
    {
        return parent::canAccess() && (auth()->user()?->can(ModulePermissions::LIBRARY) ?? false);
    }

    protected function records()
    {
        return $this->library()->materials(static::KIND);
    }

    private function sourceDocuments()
    {
        return $this->records()->whereNull('parse_job')
            ->where(fn ($query) => $query->where('usage_mode', 'source_document')
                ->orWhere(fn ($legacy) => $legacy->whereNull('usage_mode')->whereNotNull('document')));
    }

    private function tableQuery(): Builder
    {
        $user = auth()->user();

        $query = Material::query()
            ->join('users', 'users.id', '=', 'materials.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'materials.group_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'materials'))
            ->where('materials.kind', static::KIND)
            ->select(['materials.*', 'users.name as author_name', 'groups.name as group_name']);

        if (static::MODE === 'documents') {
            $query->where(function (Builder $sub): void {
                $sub->where('materials.usage_mode', 'source_document')
                    ->orWhere(function (Builder $legacy): void {
                        $legacy->whereNull('materials.usage_mode')
                            ->where(function (Builder $doc): void {
                                $doc->whereNotNull('materials.parse_job')
                                    ->orWhere('materials.body', '')
                                    ->orWhereNull('materials.body');
                            });
                    });
            });
        } elseif (static::MODE === 'generator') {
            $query->where(function (Builder $sub): void {
                $sub->whereIn('materials.usage_mode', ['virtual_exam', 'physical_exam'])
                    ->orWhere(function (Builder $legacy): void {
                        $legacy->whereNull('materials.usage_mode')
                            ->whereNull('materials.parse_job')
                            ->where('materials.body', '!=', '');
                    });
            });
        }

        return $query;
    }

    public function table(Table $table): Table
    {
        $tz = 'America/Guayaquil';
        $isDocumentsOnly = static::MODE === 'documents';
        $isGenerator = static::MODE === 'generator';

        $columns = [
            TextColumn::make('title')
                ->label('Nombre')
                ->weight('semibold')
                ->sortable()
                ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(materials.title) like ?', ['%'.mb_strtolower($search).'%']))
                ->description(function (Material $record) use ($isDocumentsOnly): string {
                    if ($record->parse_job === DocumentIngestion::QUEUED_UPLOAD_STATE) {
                        return 'Subiendo archivo a MinerU en segundo plano…';
                    }
                    if ($record->parse_job) {
                        $analyzed = (int) DB::table('book_page_analyses')->where('material_id', $record->id)->count();
                        if ($analyzed > 0) {
                            $opts = json_decode((string) $record->parse_options, true) ?: [];
                            $expected = 0;
                            foreach (($opts['tasks'] ?? []) as $t) {
                                if (is_array($t) && preg_match('/^\d+-(\d+)$/', (string) ($t['range'] ?? ''), $rm)) {
                                    $expected = max($expected, (int) $rm[1]);
                                }
                            }

                            return $expected > 0
                                ? "Indexando {$analyzed} / {$expected} págs.…"
                                : "Indexando {$analyzed} págs. analizadas…";
                        }

                        return 'Extrayendo e interpretando páginas…';
                    }
                    if ($isDocumentsOnly) {
                        $opts = json_decode((string) $record->parse_options, true) ?: [];
                        if (! empty($opts['upload_error'])) {
                            return (string) $opts['upload_error'];
                        }
                        $meta = [];
                        if ($record->page_count > 0) {
                            $meta[] = $record->page_count.' págs. indexadas';
                        }
                        if ($record->images_count > 0) {
                            $meta[] = $record->images_count.' figuras';
                        }

                        return $meta !== [] ? implode(' · ', $meta) : 'Sin páginas indexadas';
                    }

                    return Str::limit(trim((string) ($record->body ?: 'Sin contenido')), 90);
                }),
        ];

        if ($isGenerator) {
            $columns[] = TextColumn::make('usage_mode')
                ->label('Modalidad')
                ->badge()
                ->state(fn (Material $record): string => $record->usage_mode === 'physical_exam'
                    ? 'Físico (PDF / Word)'
                    : ($record->usage_mode === 'virtual_exam' ? 'Virtual (llamada)' : 'Sin modalidad'))
                ->color(fn (Material $record): string => $record->usage_mode === 'physical_exam' ? 'warning' : 'primary');
        }

        $columns[] = TextColumn::make('group_name')
            ->label('Grupo')
            ->badge()
            ->color('info')
            ->placeholder('Sin grupo')
            ->sortable()
            ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(coalesce(groups.name, \'\')) like ?', ['%'.mb_strtolower($search).'%']));

        $columns[] = TextColumn::make('author_name')
            ->label('Académico')
            ->sortable()
            ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw('lower(users.name) like ?', ['%'.mb_strtolower($search).'%']));

        $columns[] = TextColumn::make('summary_badge')
            ->label($isDocumentsOnly ? 'Estado del índice' : ($isGenerator ? 'Preguntas' : 'Estado'))
            ->badge()
            ->state(function (Material $record) use ($isDocumentsOnly, $isGenerator): string {
                if ($record->parse_job === DocumentIngestion::QUEUED_UPLOAD_STATE) {
                    return 'Subiendo…';
                }
                if ($record->parse_job) {
                    return 'Procesando…';
                }
                if ($isDocumentsOnly) {
                    $opts = json_decode((string) $record->parse_options, true) ?: [];
                    if (! empty($opts['upload_error'])) {
                        return 'Error';
                    }

                    return $record->page_count > 0 ? 'Indexado' : 'Sin índice';
                }
                if ($isGenerator) {
                    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $record->body))));

                    return count($lines).' '.(count($lines) === 1 ? 'pregunta' : 'preguntas');
                }

                return 'Listo';
            })
            ->color(function (Material $record) use ($isDocumentsOnly): string {
                if ($isDocumentsOnly) {
                    $opts = json_decode((string) $record->parse_options, true) ?: [];
                    if (! empty($opts['upload_error'])) {
                        return 'danger';
                    }
                }

                return $record->parse_job || ($isDocumentsOnly && ! $record->page_count) ? 'warning' : 'success';
            });

        $columns[] = TextColumn::make('updated_at')
            ->label('Actualizado (EC)')
            ->sortable()
            ->formatStateUsing(fn ($state) => $state ? Carbon::parse($state, 'UTC')->timezone($tz)->format('d/m/Y H:i') : '—');

        $filters = [
            SelectFilter::make('group_id')
                ->label('Grupo')
                ->placeholder('Todos los grupos')
                ->searchable()
                ->options(fn () => $this->library()->groupOptions())
                ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                    ? $query->where('materials.group_id', (int) $data['value'])
                    : $query),
        ];

        if ($isGenerator) {
            $filters[] = SelectFilter::make('usage_mode')
                ->label('Modalidad')
                ->placeholder('Todas')
                ->options([
                    'physical_exam' => 'Examen físico (PDF / Word)',
                    'virtual_exam' => 'Evaluación virtual (Oral IA)',
                ])
                ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                    ? $query->where('materials.usage_mode', $data['value'])
                    : $query);
        }

        return $table
            ->heading($isDocumentsOnly ? 'Mis documentos' : ($isGenerator ? 'Cuestionarios y pruebas generadas' : 'Rúbricas de calificación'))
            ->description($isDocumentsOnly
                ? 'Sube un PDF, DOCX o TXT para organizar su contenido por capítulos y secciones.'
                : ($isGenerator
                    ? 'Elige un documento y genera un cuestionario para imprimir o para evaluar por llamada.'
                    : 'Define los criterios y puntajes sobre 100 para calificar las respuestas basadas en el conocimiento del libro.'))
            ->query(fn (): Builder => $this->tableQuery())
            ->defaultSort('materials.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar por título, académico o contenido…')
            ->poll(fn () => $isDocumentsOnly && $this->tableQuery()->whereNotNull('materials.parse_job')->exists() ? '8s' : null)
            ->columns($columns)
            ->filters($filters, layout: FiltersLayout::AboveContent)
            ->actions([
                Tables\Actions\Action::make('view')
                    ->label($isDocumentsOnly ? 'Ver índice' : 'Ver')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalWidth('4xl')
                    ->modalHeading(fn (Material $record) => $record->title)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (Material $record) => $this->renderMaterialModal($record)),

                Tables\Actions\Action::make('createEvaluation')
                    ->label('Crear evaluación')
                    ->icon('heroicon-o-microphone')
                    ->visible(fn (Material $record) => $isGenerator && $record->usage_mode === 'virtual_exam'
                        && blank($record->parse_job) && filled($record->body)
                        && auth()->user()->can('exams.manage') && auth()->user()->can(ModulePermissions::EVALUATIONS))
                    ->url(function (Material $record): string {
                        $page = auth()->user()->role === 'representative'
                            ? \App\Filament\Academic\Evaluations::class : Workspace::class;

                        return $page::getUrl(['action' => 'createExam', 'actionArguments' => ['questionnaire' => $record->id]]);
                    }),

                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('pdfExam')
                        ->label('PDF Examen')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('primary')
                        ->visible(fn (Material $record) => $isGenerator && $record->usage_mode === 'physical_exam' && empty($record->parse_job) && filled(trim((string) $record->body)))
                        ->url(fn (Material $record) => route('library.questionnaire.pdf', ['material' => $record->id])),

                    Tables\Actions\Action::make('pdfKey')
                        ->label('PDF Clave')
                        ->icon('heroicon-o-document-check')
                        ->color('gray')
                        ->visible(fn (Material $record) => $isGenerator && $record->usage_mode === 'physical_exam' && empty($record->parse_job) && filled(trim((string) $record->body)))
                        ->url(fn (Material $record) => route('library.questionnaire.pdf', ['material' => $record->id, 'answers' => 1])),

                    Tables\Actions\Action::make('docxExam')
                        ->label('Word (.docx)')
                        ->icon('heroicon-o-document-text')
                        ->color('info')
                        ->visible(fn (Material $record) => $isGenerator && $record->usage_mode === 'physical_exam' && empty($record->parse_job) && filled(trim((string) $record->body)))
                        ->url(fn (Material $record) => route('library.questionnaire.docx', ['material' => $record->id])),

                    Tables\Actions\Action::make('docxKey')
                        ->label('Word Clave')
                        ->icon('heroicon-o-clipboard-document-list')
                        ->color('gray')
                        ->visible(fn (Material $record) => $isGenerator && $record->usage_mode === 'physical_exam' && empty($record->parse_job) && filled(trim((string) $record->body)))
                        ->url(fn (Material $record) => route('library.questionnaire.docx', ['material' => $record->id, 'answers' => 1])),
                ])->label('Descargar')->icon('heroicon-o-arrow-down-tray')->link(),

                Tables\Actions\Action::make('refresh')
                    ->label('Consultar progreso')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (Material $record) => $isDocumentsOnly && filled($record->parse_job) && $record->parse_job !== DocumentIngestion::QUEUED_UPLOAD_STATE)
                    ->action(fn (Material $record) => $this->refreshDocument((int) $record->id)),

                Tables\Actions\Action::make('reindexSections')
                    ->label('Reconstruir índice')
                    ->requiresConfirmation()
                    ->modalDescription('Las páginas sin análisis guardado se enviarán a Gemini y pueden generar costos.')
                    ->icon('heroicon-o-funnel')
                    ->color('info')
                    ->visible(fn (Material $record) => $isDocumentsOnly && empty($record->parse_job) && ((int) $record->page_count > 0 || filled($record->document)))
                    ->action(function (Material $record): void {
                        $summary = app(BookIndexer::class)->reindexFromStoredChunks((int) $record->id);
                        Notification::make()
                            ->success()
                            ->title("Índice reconstruido ({$summary['sections_count']} secciones)")
                            ->send();
                    }),

                Tables\Actions\Action::make('edit')
                    ->label('Editar')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn () => ! $isDocumentsOnly && ! $isGenerator)
                    ->form($this->fields())
                    ->fillForm(fn (Material $record) => [
                        'usage_mode' => $record->usage_mode ?: 'virtual_exam',
                        'document' => $record->document ? mb_substr((string) $record->document, 0, 32000) : null,
                        'expected' => $record->expected,
                        ...($record->details ? json_decode($record->details, true) : ['title' => $record->title, 'body' => $record->body]),
                    ])
                    ->action(function (Material $record, array $data): void {
                        $this->records()->where('materials.id', $record->id)->update([
                            ...$this->prepare($data, includeGroup: false),
                            'parse_job' => null,
                            'updated_at' => now(),
                        ]);
                        Notification::make()->success()->title('Cambios guardados.')->send();
                    }),

                Tables\Actions\Action::make('delete')
                    ->label('Eliminar')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('¿Eliminar elemento de la biblioteca?')
                    ->modalDescription('Se borrará este elemento junto con sus secciones, fragmentos e imágenes indexadas si existen.')
                    ->action(function (Material $record): void {
                        $opts = json_decode((string) $record->parse_options, true) ?: [];
                        if (! empty($opts['pending_path'])) {
                            Storage::disk('local')->delete((string) $opts['pending_path']);
                        }
                        $imagePaths = DB::table('book_images')
                            ->where('material_id', $record->id)
                            ->pluck('storage_path')
                            ->all();
                        foreach ($imagePaths as $path) {
                            if (filled($path)) {
                                Storage::disk('local')->delete((string) $path);
                            }
                        }
                        DB::table('book_images')->where('material_id', $record->id)->delete();
                        DB::table('book_chunks')->where('material_id', $record->id)->delete();
                        DB::table('book_sections')->where('material_id', $record->id)->delete();
                        $this->records()->where('materials.id', $record->id)->delete();
                        Notification::make()->success()->title('Elemento eliminado de la biblioteca.')->send();
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading($isDocumentsOnly ? 'Aún no hay documentos' : 'Todavía no hay elementos')
            ->emptyStateDescription($isDocumentsOnly
                ? 'Sube un archivo para crear su índice.'
                : 'Usa las acciones de arriba para crear el primer elemento.');
    }

    private function renderMaterialModal(Material $record): HtmlString
    {
        if (static::MODE === 'documents') {
            $sections = DB::table('book_sections')->where('material_id', $record->id)->orderBy('position')->get();
            $children = $sections->whereNotNull('parent_id')->groupBy('parent_id');
            $roots = $sections->whereNull('parent_id')->values();

            return new HtmlString(view('filament.document-index', [
                'record' => $record,
                'roots' => $roots,
                'children' => $children,
                'hasReader' => app(BookIndexer::class)->hasAnalysis((int) $record->id),
            ])->render());
        }

        return new HtmlString(view('filament.material-preview', [
            'record' => $record,
            'items' => static::MODE === 'generator'
                ? app(QuestionnaireFormatter::class)->items($record, embedImagesForPdf: false) : [],
        ])->render());
    }

    protected function getHeaderActions(): array
    {
        if (static::MODE === 'documents') {
            return [
                Action::make('upload')
                    ->label(static::LABEL)
                    ->modalSubmitActionLabel('Subir e indexar')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('primary')
                    ->form([
                        TextInput::make('title')
                            ->label('Nombre del libro o documento')
                            ->helperText('Usa un nombre identificable (ej. Biología General · Edición 2026).')
                            ->required()
                            ->maxLength(150),
                        Select::make('tier')
                            ->label('Modo de extracción MinerU')
                            ->options([
                                'vlm' => 'MinerU VLM (recomendado · texto, tablas y figuras reales)',
                                'pipeline' => 'MinerU Pipeline (rápido · DocLayout-YOLO + OCR)',
                            ])
                            ->default((string) config('exam.mineru_model', 'vlm'))
                            ->required(),
                        FileUpload::make('file')
                            ->label('TXT, PDF o DOCX (hasta 150 MB)')
                            ->helperText('MinerU extrae texto, tablas y figuras reales de los PDF y DOCX. Gemini interpreta cada página para construir el índice.')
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
                        abort_unless(static::MODE === 'documents', 403);
                        $library = $this->library();
                        $groupId = $library->resolveGroupId(null);
                        try {
                            $staged = app(DocumentIngestion::class)->stageUpload($data['file'], [
                                'tier' => $data['tier'] ?? 'vlm',
                                'extract_images' => true,
                            ]);
                        } catch (\Throwable $e) {
                            report($e);
                            Notification::make()->danger()->title('No se pudo procesar el archivo. Comprueba el formato y el tamaño máximo (150 MB).')->send();

                            return;
                        }
                        $pendingPath = $staged['pending_path'] ?? null;
                        $originalName = $staged['original_name'] ?? '';
                        $tier = $staged['tier'] ?? 'vlm';
                        $extractImages = (bool) ($staged['extract_images'] ?? true);
                        unset($staged['pending_path'], $staged['original_name'], $staged['tier'], $staged['extract_images']);

                        $id = $this->saveMaterial([
                            'title' => $data['title'],
                            'group_id' => $groupId,
                            'usage_mode' => 'source_document',
                            ...$staged,
                        ]);

                        if ($pendingPath !== null) {
                            UploadDocumentToMineru::dispatch(
                                materialId: $id,
                                storagePath: $pendingPath,
                                originalName: $originalName,
                                tier: $tier,
                                extractImages: $extractImages,
                                groupId: $groupId,
                                userId: auth()->id(),
                                institutionId: auth()->user()?->institution_id,
                            );
                            Notification::make()->success()->title('Documento recibido. Se está subiendo y procesando en segundo plano.')->send();

                            return;
                        }

                        if (! empty($staged['document'])) {
                            app(BookIndexer::class)->indexPlainText($id, (string) $staged['document']);
                        }
                        Notification::make()->success()->title('Documento registrado en la biblioteca.')->send();
                    }),
            ];
        }

        if (static::MODE === 'generator') {
            return [
                Action::make('generateGraph')
                    ->label('Generar con IA')
                    ->icon('heroicon-o-sparkles')
                    ->color('primary')
                    ->modalWidth('3xl')
                    ->modalHeading('Generar cuestionario con IA')
                    ->modalDescription('Elige la modalidad y el contenido del documento. Los cuestionarios físicos se descargan. Solo los virtuales se usan en llamadas.')
                    ->modalSubmitActionLabel('Generar con IA')
                    ->form([
                        Select::make('usage_mode')
                            ->label('Destino del cuestionario')
                            ->options([
                                'physical_exam' => 'Físico · PDF o Word',
                                'virtual_exam' => 'Virtual · Evaluación oral por llamada',
                            ])
                            ->default('physical_exam')
                            ->live()
                            ->required(),

                        Select::make('source_material_id')
                            ->label('Documento fuente')
                            ->helperText('La IA usará todo el documento salvo que elijas capítulos o un rango de páginas.')
                            ->afterStateUpdated(function (\Filament\Forms\Set $set): void {
                                $set('section_ids', []);
                                $set('page_start', null);
                                $set('page_end', null);
                            })
                            ->options(fn () => $this->sourceDocuments()
                                ->orderByDesc('id')
                                ->pluck('title', 'id')
                                ->all())
                            ->searchable()
                            ->required()
                            ->live(),

                        Select::make('section_ids')
                            ->label('Capítulos o secciones (opcional)')
                            ->multiple()
                            ->searchable()
                            ->placeholder('Todo el documento o usar rango manual de páginas debajo')
                            ->options(fn (Get $get): array => filled($get('source_material_id'))
                                ? app(BookIndexer::class)->sectionOptions((int) $get('source_material_id'))
                                : [])
                            ->helperText('Acota los capítulos exactos a evaluar sin cargar el libro completo.'),

                        Grid::make(2)->schema([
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
                        ]),

                        TextInput::make('title')
                            ->label('Nombre del examen o cuestionario')
                            ->placeholder('Ej. Parcial 1 · Unidad 1')
                            ->required()
                            ->maxLength(150),

                        TextInput::make('oral_count')
                            ->label('Cantidad de preguntas para la llamada')
                            ->helperText('La IA generará una pregunta abierta y una respuesta esperada por turno. La persona tendrá 60 segundos para responder en voz alta.')
                            ->visible(fn (Get $get) => $get('usage_mode') === 'virtual_exam')
                            ->integer()->required()->minValue(1)->maxValue(15)->default(5),

                        Section::make('Cantidad por formato físico (0 = no incluir · máximo 30 en total)')
                            ->visible(fn (Get $get) => $get('usage_mode') === 'physical_exam')
                            ->schema([
                                Grid::make(2)->schema([
                                    TextInput::make('qty_multiple_choice')
                                        ->label('Opción múltiple (A, B, C, D)')
                                        ->integer()
                                        ->minValue(0)
                                        ->maxValue(15)
                                        ->default(3),
                                    TextInput::make('qty_true_false')
                                        ->label('Verdadero o falso (con justificación)')
                                        ->integer()
                                        ->minValue(0)
                                        ->maxValue(15)
                                        ->default(3),
                                    TextInput::make('qty_open_ended')
                                        ->label('Preguntas abiertas con respuesta esperada')
                                        ->integer()
                                        ->minValue(0)
                                        ->maxValue(15)
                                        ->default(2),
                                    TextInput::make('qty_fill_blank')
                                        ->label('Completar espacios en blanco')
                                        ->integer()
                                        ->minValue(0)
                                        ->maxValue(15)
                                        ->default(0),
                                    TextInput::make('qty_matching')
                                        ->label('Relacionar columnas / Unir con línea')
                                        ->integer()
                                        ->minValue(0)
                                        ->maxValue(15)
                                        ->default(0),
                                    TextInput::make('qty_sequence')
                                        ->label('Secuencia lógica / Ordenamiento')
                                        ->integer()
                                        ->minValue(0)
                                        ->maxValue(15)
                                        ->default(0),
                                ]),
                            ]),
                    ])
                    ->action(function (array $data): void {
                        abort_unless(static::MODE === 'generator', 403);
                        $library = $this->library();
                        $sourceId = (int) $data['source_material_id'];
                        abort_unless($this->sourceDocuments()->where('materials.id', $sourceId)->exists(), 404);
                        $groupId = $library->resolveGroupId(null);

                        $questionsByType = [];
                        foreach (array_keys(QuestionGraph::GENERATOR_QUESTION_TYPES) as $typeKey) {
                            $qty = (int) ($data['qty_'.$typeKey] ?? 0);
                            if ($qty > 0) {
                                $questionsByType[$typeKey] = $qty;
                            }
                        }

                        if ($data['usage_mode'] === 'virtual_exam') {
                            $questionsByType = ['open_ended' => (int) $data['oral_count']];
                        }

                        if ($questionsByType === []) {
                            Notification::make()
                                ->warning()
                                ->title('Indica al menos 1 pregunta en alguno de los tipos.')
                                ->send();

                            return;
                        }

                        if (array_sum($questionsByType) > 30) {
                            Notification::make()
                                ->warning()
                                ->title('El total máximo por examen es de 30 preguntas.')
                                ->send();

                            return;
                        }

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
                                'question_types' => array_keys($questionsByType),
                                'questions_by_type' => $questionsByType,
                                'usage_mode' => $data['usage_mode'] ?? 'physical_exam',
                                'create_scenario' => false,
                            ]);
                        } catch (\Throwable $error) {
                            Notification::make()
                                ->danger()
                                ->title('No se pudo completar la generación con IA')
                                ->body($error->getMessage())
                                ->send();

                            return;
                        }

                        $traceNote = ! empty($summary['langsmith_run_id'])
                            ? ' LangSmith Run: '.$summary['langsmith_run_id'].'.'
                            : '';
                        Notification::make()
                            ->success()
                            ->title("Generadas {$summary['questions_count']} preguntas ({$summary['total_tokens']} tokens).")
                            ->body(($data['usage_mode'] === 'virtual_exam'
                                ? 'Usa «Crear evaluación» para preparar la llamada.'
                                : 'Descarga el examen y su clave en PDF o Word.').$traceNote)
                            ->send();
                    }),

            ];
        }

        return [
            Action::make('create')
                ->label(static::LABEL)
                ->modalSubmitActionLabel('Guardar')
                ->form([TeachingExamples::selector(static::KIND), ...$this->fields()])
                ->action(fn (array $data) => $this->saveMaterial($this->prepare($data))),
        ];
    }

    private function fields(): array
    {
        [$noun, $help, $hint] = match (static::KIND) {
            'rubric' => ['de la rúbrica', 'Explica qué evidencia debe buscar quien califica. Puedes escribir toda la guía aquí o desglosar los puntos debajo.', 'Valora la precisión conceptual, dominio del libro y claridad de la respuesta.'],
            default => ['del cuestionario', 'Escribe una pregunta por línea. Cada turno oral dura 60 segundos. Omite las respuestas aquí.', '¿Cómo verificarías el resultado?'],
        };

        $fields = [
            TextInput::make('title')->label('Nombre '.$noun)->helperText('Incluye la materia y el tema.')->placeholder('Contabilidad · Partida doble')->required()->maxLength(150),
        ];

        $fields[] = Textarea::make('body')->label(static::FIELD)->helperText($help)->placeholder($hint)->required()->rows(5)->maxLength(16000);

        if (static::KIND === 'questions') {
            $fields[] = Textarea::make('expected')->label('Respuestas esperadas')->helperText('Una por línea, en el mismo orden. Usa un guion si falta la solución.')->rows(6)->maxLength(30000);
            $fields[] = Textarea::make('document')->label('Documento de referencia (opcional)')->helperText('Texto de conocimiento del libro para evaluaciones orales virtuales.')->rows(7);
        }
        if (static::KIND === 'rubric') {
            $fields[] = Repeater::make('criteria')->label('Distribución de puntos')->defaultItems(0)->maxItems(15)
                ->helperText('Si desglosas la nota, los criterios deben sumar 100 puntos.')->addActionLabel('Añadir criterio')->columns(3)
                ->schema([
                    Textarea::make('description')->label('Criterio observable')->helperText('Describe qué debe incluir la respuesta para obtener el puntaje completo.')->placeholder('Explica con exactitud el concepto del texto.')->columnSpan(2)->required()->maxLength(500)->rows(2),
                    TextInput::make('points')->label('Puntos')->helperText('Máximo para este criterio sobre 100.')->integer()->minValue(1)->maxValue(100)->required(),
                ]);
        }

        return $fields;
    }

    private function prepare(array $data, bool $includeGroup = true): array
    {
        if (! empty($data['criteria']) && collect($data['criteria'])->sum('points') != 100) {
            throw ValidationException::withMessages(['mountedActionsData.0.criteria' => 'Ajusta los puntos para que sumen 100.']);
        }
        $extra = [];
        if (static::KIND === 'questions') {
            Questionnaire::checkExpected($data['body'], $data['expected'] ?? null);
            $extra = [
                'document' => $data['document'] ?? null,
                'expected' => $data['expected'] ?? null,
                'usage_mode' => in_array($data['usage_mode'] ?? null, ['virtual_exam', 'physical_exam', 'source_document'], true)
                    ? $data['usage_mode']
                    : 'virtual_exam',
            ];
            unset($data['document'], $data['expected'], $data['usage_mode']);
        }
        $body = TeachingExamples::content($data);
        if (mb_strlen($body) > 16000) {
            throw ValidationException::withMessages(['mountedActionsData.0.body' => 'Reduce el contenido total a 16 000 caracteres.']);
        }

        unset($data['group_id']);
        $groupField = $includeGroup ? ['group_id' => $this->library()->resolveGroupId(null)] : [];

        return [...$extra, ...$groupField, 'title' => $data['title'], 'body' => $body, 'details' => json_encode($data, JSON_THROW_ON_ERROR)];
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
        return Action::make('edit')->label('Editar')->visible(fn () => static::MODE === 'rubric')->form($this->fields())
            ->fillForm(function (array $arguments) {
                $row = $this->records()->where('id', $arguments['id'])->firstOrFail();

                return [
                    'usage_mode' => $row->usage_mode ?: 'virtual_exam',
                    'document' => $row->document ? mb_substr((string) $row->document, 0, 32000) : null,
                    'expected' => $row->expected,
                    ...($row->details ? json_decode($row->details, true) : ['title' => $row->title, 'body' => $row->body]),
                ];
            })
            ->action(fn (array $arguments, array $data) => $this->records()->where('id', $arguments['id'])->update([...$this->prepare($data, includeGroup: false), 'parse_job' => null, 'updated_at' => now()]));
    }

    public function refreshDocument(int $id): void
    {
        abort_unless(static::KIND === 'questions', 403);
        $record = $this->records()
            ->whereNotNull('parse_job')
            ->where('parse_job', '!=', DocumentIngestion::QUEUED_UPLOAD_STATE)
            ->where('id', $id)
            ->firstOrFail();
        try {
            $result = app(Questionnaire::class)->result($record->parse_job, $record);
        } catch (\Throwable $e) {
            report($e);
            if (str_contains($e->getMessage(), 'MinerU finalizó con estado')) {
                $opts = json_decode((string) $record->parse_options, true) ?: [];
                unset($opts['pending_path']);
                $opts['upload_error'] = mb_substr($e->getMessage(), 0, 240);
                $this->records()->where('id', $id)->where('parse_job', $record->parse_job)->update([
                    'parse_job' => null,
                    'parse_options' => json_encode($opts, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
                Notification::make()->danger()->title($e->getMessage())->send();

                return;
            }
            $this->records()->where('id', $id)->where('parse_job', $record->parse_job)->update(['updated_at' => now()]);
            Notification::make()->danger()->title('Extracción fallida. Reintenta más tarde.')->send();

            return;
        }
        if ($result === null) {
            return;
        }
        $this->records()->where('id', $id)->where('parse_job', $record->parse_job)->update([...$result, 'parse_job' => null, 'updated_at' => now()]);
    }
}
