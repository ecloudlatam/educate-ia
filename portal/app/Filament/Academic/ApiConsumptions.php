<?php

namespace App\Filament\Academic;

use App\Models\ApiConsumption;
use App\Models\User;
use App\Services\ModulePermissions;
use App\Services\Practices;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\HtmlString;

class ApiConsumptions extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?string $title = 'Consumo API';

    protected static ?string $navigationLabel = 'Consumo API';

    protected static ?string $navigationGroup = 'Monitoreo';

    protected static ?int $navigationSort = 10;

    protected static string $view = 'filament.api-consumptions';

    public static function getRoutePath(): string
    {
        return '/consumo-api';
    }

    public static function canAccess(): bool
    {
        $panel = Filament::getCurrentPanel();
        $user = Filament::auth()->user();
        if (! $panel || ! $user || ! $user->canAccessPanel($panel)) {
            return false;
        }
        if ($user->role === 'teacher') {
            return $user->can(ModulePermissions::MONITORING);
        }

        return true;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('langgraphTopology')
                ->label('Ver grafo LangGraph / LangSmith')
                ->icon('heroicon-o-share')
                ->color('gray')
                ->modalHeading('Topología LangGraph (educa_question_graph) y LangSmith')
                ->modalWidth('4xl')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cerrar')
                ->modalContent(fn (): HtmlString => $this->renderLangGraphModal()),
        ];
    }

    private function renderLangGraphModal(): HtmlString
    {
        $mermaid = <<<'MERMAID'
graph TD
    __start__([__start__]) --> index_slice[index_slice · PageIndex SQL]
    index_slice -.-> node_multiple_choice[node_multiple_choice]
    index_slice -.-> node_open_ended[node_open_ended]
    index_slice -.-> node_true_false[node_true_false]
    index_slice -.-> node_fill_blank[node_fill_blank]
    index_slice -.-> node_matching[node_matching]
    index_slice -.-> node_sequence[node_sequence]
    index_slice -.-> node_image_choice[node_image_choice · Figuras PDF]
    node_multiple_choice --> join_questions[join_questions]
    node_open_ended --> join_questions
    node_true_false --> join_questions
    node_fill_blank --> join_questions
    node_matching --> join_questions
    node_sequence --> join_questions
    node_image_choice --> join_questions
    join_questions -.-> node_scenario[node_scenario]
    join_questions -.-> compile_material[compile_material]
    node_scenario --> compile_material
    compile_material --> __end__([__end__])
MERMAID;
        $project = 'educate-ia';
        $tracingActive = false;

        if (filled(config('exam.internal_token'))) {
            try {
                $res = Http::baseUrl((string) config('exam.agents_url'))
                    ->withToken((string) config('exam.internal_token'))
                    ->acceptJson()
                    ->timeout(5)
                    ->get('/graph/topology');
                if ($res->successful()) {
                    $mermaid = (string) ($res->json('mermaid') ?: $mermaid);
                    $project = (string) ($res->json('langsmith_project') ?: $project);
                    $tracingActive = (bool) $res->json('langsmith_tracing');
                }
            } catch (\Throwable) {
                // Fallback a la definición estática del grafo cuando agents no está corriendo localmente
            }
        }

        $badge = $tracingActive
            ? '<span class="rounded bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-800">LangSmith Tracing ACTIVO ('.e($project).')</span>'
            : '<span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">Configura LANGSMITH_API_KEY en agents/.env para trazas en vivo</span>';

        return new HtmlString(
            '<div class="space-y-4 text-sm">'
            .'<div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-gray-50 p-3 dark:bg-gray-800">'
            .'<div><strong>Grafo registrado en <code>langgraph.json</code>:</strong> <code>educa_question_graph</code> (<code>./agents/app/graphs/questions/graph.py:graph</code>)</div>'
            .$badge
            .'</div>'
            .'<div class="rounded-lg border border-gray-200 p-3 text-xs text-gray-700 dark:border-gray-700 dark:text-gray-300">'
            .'<strong>Abrir visualmente en LangSmith / LangGraph Studio:</strong>'
            .'<pre class="mt-1 rounded bg-gray-900 p-2 text-gray-100">pip install -U "langgraph-cli[inmem]" -r agents/requirements.txt'."\n".'langgraph dev</pre>'
            .'</div>'
            .'<div><strong class="block mb-1">Definición Mermaid compilada por LangGraph</strong>'
            .'<pre class="max-h-80 overflow-auto rounded-lg bg-gray-900 p-3 text-xs text-teal-200" style="white-space:pre-wrap">'.e($mermaid).'</pre></div>'
            .'</div>'
        );
    }

    private function scopedQuery(): Builder
    {
        /** @var User $user */
        $user = auth()->user();

        $query = ApiConsumption::query()
            ->leftJoin('users', 'users.id', '=', 'api_consumptions.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'api_consumptions.group_id')
            ->leftJoin('materials', 'materials.id', '=', 'api_consumptions.material_id')
            ->select([
                'api_consumptions.*',
                'users.name as user_name',
                'groups.name as group_name',
                'materials.title as material_title',
            ]);

        if ($user->role === 'superuser') {
            return $query;
        }

        $query->where('api_consumptions.institution_id', $user->institution_id);

        if ($user->role === 'teacher') {
            $groupIds = $user->groupIds();
            $query->where(function (Builder $scope) use ($user, $groupIds): void {
                $scope->where('api_consumptions.user_id', $user->id);
                if ($groupIds !== []) {
                    $scope->orWhereIn('api_consumptions.group_id', $groupIds);
                }
            });
        }

        return $query;
    }

    protected function getViewData(): array
    {
        $base = $this->scopedQuery()->reorder();

        $totals = (clone $base)->selectRaw(
            'count(*) as calls_count,
             coalesce(sum(api_consumptions.prompt_tokens), 0) as prompt_sum,
             coalesce(sum(api_consumptions.completion_tokens), 0) as completion_sum,
             coalesce(sum(api_consumptions.total_tokens), 0) as tokens_sum,
             coalesce(sum(api_consumptions.credits_used), 0) as credits_sum,
             coalesce(sum(api_consumptions.estimated_cost_usd), 0) as cost_sum'
        )->first();

        $perMember = (clone $base)
            ->select([
                DB::raw("coalesce(users.name, 'Sistema / Automático') as member_name"),
                DB::raw("coalesce(groups.name, 'Sin grupo') as member_group"),
                DB::raw('count(*) as calls_count'),
                DB::raw('coalesce(sum(api_consumptions.prompt_tokens), 0) as prompt_sum'),
                DB::raw('coalesce(sum(api_consumptions.completion_tokens), 0) as completion_sum'),
                DB::raw('coalesce(sum(api_consumptions.total_tokens), 0) as tokens_sum'),
                DB::raw('coalesce(sum(api_consumptions.credits_used), 0) as credits_sum'),
                DB::raw('coalesce(sum(api_consumptions.estimated_cost_usd), 0) as cost_sum'),
            ])
            ->groupBy(
                DB::raw("coalesce(users.name, 'Sistema / Automático')"),
                DB::raw("coalesce(groups.name, 'Sin grupo')")
            )
            ->orderByDesc(DB::raw('coalesce(sum(api_consumptions.total_tokens), 0)'))
            ->limit(25)
            ->get();

        return [
            'totals' => $totals,
            'perMember' => $perMember,
        ];
    }

    private function groupFilterOptions(): array
    {
        /** @var User $user */
        $user = auth()->user();
        if ($user->role === 'superuser') {
            return DB::table('groups')->orderBy('name')->pluck('name', 'id')->all();
        }

        return (new Practices($user))->groupOptions();
    }

    private function userFilterOptions(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $query = DB::table('users')->orderBy('name');
        if ($user->role !== 'superuser') {
            $query->where('institution_id', $user->institution_id);
        }

        return $query->pluck('name', 'id')->all();
    }

    public function table(Table $table): Table
    {
        $tz = 'America/Guayaquil';

        return $table
            ->heading('Historial detallado de llamadas y tokens')
            ->description('Cada extracción documental (MinerU / LlamaParse) y cada nodo ejecutado en Gemini registra fecha, hora, grupo, envío, respuesta y consumo.')
            ->query(fn (): Builder => $this->scopedQuery())
            ->defaultSort('api_consumptions.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar por operación, modelo, usuario o documento…')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Fecha y momento (EC)')
                    ->sortable()
                    ->formatStateUsing(fn ($state) => $state ? Carbon::parse($state, 'UTC')->timezone($tz)->format('d/m/Y H:i:s') : '—'),

                TextColumn::make('user_name')
                    ->label('Usuario')
                    ->placeholder('Automático')
                    ->weight('semibold')
                    ->searchable(query: fn (Builder $q, string $search) => $q->orWhereRaw("lower(coalesce(users.name, '')) like ?", ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('group_name')
                    ->label('Grupo')
                    ->badge()
                    ->color('info')
                    ->placeholder('Sin grupo')
                    ->sortable(),

                TextColumn::make('provider')
                    ->label('Proveedor / Modelo')
                    ->badge()
                    ->formatStateUsing(fn (ApiConsumption $record): string => strtoupper($record->provider).($record->model ? ' · '.$record->model : ''))
                    ->color(fn (ApiConsumption $record): string => $record->provider === 'gemini' ? 'primary' : 'warning'),

                TextColumn::make('extracted_type')
                    ->label('Qué se sacó')
                    ->wrap()
                    ->description(fn (ApiConsumption $record) => $record->material_title ? 'Documento: '.$record->material_title : null)
                    ->searchable(query: fn (Builder $q, string $search) => $q
                        ->orWhereRaw('lower(api_consumptions.extracted_type) like ?', ['%'.mb_strtolower($search).'%'])
                        ->orWhereRaw("lower(coalesce(materials.title, '')) like ?", ['%'.mb_strtolower($search).'%'])),

                TextColumn::make('total_tokens')
                    ->label('Tokens / Créditos')
                    ->numeric()
                    ->sortable()
                    ->description(fn (ApiConsumption $record): string => $record->credits_used > 0
                        ? "Créditos PDF: {$record->credits_used}"
                        : "Entrada: {$record->prompt_tokens} · Salida: {$record->completion_tokens}"),

                TextColumn::make('estimated_cost_usd')
                    ->label('Costo est. (USD)')
                    ->sortable()
                    ->formatStateUsing(fn ($state): string => '$'.number_format((float) $state, 4)),

                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'succeeded' ? 'Exitoso' : 'Fallido')
                    ->color(fn (string $state): string => $state === 'succeeded' ? 'success' : 'danger'),
            ])
            ->filters([
                SelectFilter::make('group_id')
                    ->label('Grupo')
                    ->placeholder('Todos los grupos')
                    ->searchable()
                    ->options(fn () => $this->groupFilterOptions())
                    ->query(fn (Builder $q, array $data): Builder => filled($data['value'] ?? null)
                        ? $q->where('api_consumptions.group_id', (int) $data['value'])
                        : $q),

                SelectFilter::make('user_id')
                    ->label('Usuario')
                    ->placeholder('Todos los usuarios')
                    ->searchable()
                    ->options(fn () => $this->userFilterOptions())
                    ->query(fn (Builder $q, array $data): Builder => filled($data['value'] ?? null)
                        ? $q->where('api_consumptions.user_id', (int) $data['value'])
                        : $q),

                SelectFilter::make('provider')
                    ->label('Proveedor')
                    ->placeholder('Todos')
                    ->options([
                        'gemini' => 'Gemini (Grafo IA)',
                        'mineru' => 'MinerU (Documentos / Imágenes)',
                        'llamaparse' => 'LlamaParse (Documentos / Imágenes)',
                    ])
                    ->query(fn (Builder $q, array $data): Builder => filled($data['value'] ?? null)
                        ? $q->where('api_consumptions.provider', $data['value'])
                        : $q),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->options([
                        'succeeded' => 'Exitoso',
                        'failed' => 'Fallido',
                    ])
                    ->query(fn (Builder $q, array $data): Builder => filled($data['value'] ?? null)
                        ? $q->where('api_consumptions.status', $data['value'])
                        : $q),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(4)
            ->actions([
                Tables\Actions\Action::make('inspectPayload')
                    ->label('Ver envío y respuesta')
                    ->icon('heroicon-o-code-bracket-square')
                    ->color('gray')
                    ->modalHeading(fn (ApiConsumption $record): string => $record->extracted_type)
                    ->modalWidth('4xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(function (ApiConsumption $record) use ($tz): HtmlString {
                        $when = $record->created_at
                            ? Carbon::parse($record->created_at, 'UTC')->timezone($tz)->format('d/m/Y H:i:s')
                            : '—';
                        $sent = e($record->request_payload ?: 'Sin carga registrada.');
                        $received = e($record->response_payload ?: 'Sin respuesta registrada.');
                        $decodedReq = $record->request_payload ? json_decode($record->request_payload, true) : null;
                        $runId = is_array($decodedReq) && ! empty($decodedReq['langsmith_run_id'])
                            ? (string) $decodedReq['langsmith_run_id']
                            : null;
                        $runBanner = $runId
                            ? '<div class="rounded-lg border border-teal-200 bg-teal-50 p-2.5 text-xs text-teal-900 dark:border-teal-800 dark:bg-teal-950 dark:text-teal-200">'
                              .'<strong>LangSmith Run ID:</strong> <code>'.e($runId).'</code></div>'
                            : '';

                        return new HtmlString(
                            '<div class="space-y-4 text-sm">'
                            .$runBanner
                            .'<div class="grid grid-cols-2 gap-3 rounded-lg bg-gray-50 p-3 dark:bg-gray-800 sm:grid-cols-4">'
                            .'<div><span class="text-xs text-gray-500">Momento (EC)</span><div class="font-semibold">'.e($when).'</div></div>'
                            .'<div><span class="text-xs text-gray-500">Tokens (Ent / Sal / Total)</span><div class="font-semibold">'
                            .(int) $record->prompt_tokens.' / '.(int) $record->completion_tokens.' / '.(int) $record->total_tokens.'</div></div>'
                            .'<div><span class="text-xs text-gray-500">Créditos / Costo</span><div class="font-semibold">'
                            .(int) $record->credits_used.' créd. · $'.number_format((float) $record->estimated_cost_usd, 4).'</div></div>'
                            .'<div><span class="text-xs text-gray-500">Duración</span><div class="font-semibold">'.(int) $record->duration_ms.' ms</div></div>'
                            .'</div>'
                            .'<div><strong class="block mb-1">Lo que se envió (Request)</strong>'
                            .'<pre class="max-h-64 overflow-auto rounded-lg bg-gray-900 p-3 text-xs text-gray-100" style="white-space:pre-wrap">'.$sent.'</pre></div>'
                            .'<div><strong class="block mb-1">Qué respuesta hubo (Response)</strong>'
                            .'<pre class="max-h-72 overflow-auto rounded-lg bg-gray-900 p-3 text-xs text-emerald-100" style="white-space:pre-wrap">'.$received.'</pre></div>'
                            .'</div>'
                        );
                    }),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Aún no hay consumo registrado')
            ->emptyStateDescription('Cuando extraigas libros o ejecutes nodos del grafo de preguntas con Gemini verás cada llamada aquí.');
    }
}
