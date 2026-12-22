<?php

namespace App\Filament\Academic;

use App\Filament\Pages\Workspace;
use App\Models\StudyPlan;
use App\Models\User;
use App\Services\ModulePermissions;
use App\Services\Practices;
use App\Services\StudyPlanService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class StudyPlans extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Planes de estudio';

    protected static ?string $navigationLabel = 'Planes de estudio';

    protected static ?string $navigationGroup = 'Biblioteca';

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.study-plans';

    public ?int $activePlanId = null;

    public string $chatInput = '';

    public string $sidebarTab = 'index';

    public static function getRoutePath(): string
    {
        return '/planes-estudio';
    }

    public static function canAccess(): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        return Workspace::canAccess()
            && $user !== null
            && in_array($user->role, ['representative', 'teacher'], true)
            && $user->can('exams.manage')
            && $user->can(ModulePermissions::LIBRARY);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create_plan')
                ->label('Nuevo plan de estudio')
                ->icon('heroicon-o-sparkles')
                ->modalHeading('Iniciar chat de planificación')
                ->modalDescription('Selecciona un libro cargado en Documentos y la metodología pedagógica. El agente resumirá el libro y te preguntará qué páginas o unidad planificar.')
                ->modalSubmitActionLabel('Crear e iniciar chat')
                ->form([
                    Select::make('material_id')
                        ->label('Libro / documento')
                        ->options(fn (): array => $this->availableDocuments())
                        ->searchable()
                        ->required()
                        ->helperText('Solo aparecen documentos ya procesados en la sección Documentos.'),
                    Select::make('methodology')
                        ->label('Metodología pedagógica')
                        ->options(StudyPlanService::METHODOLOGIES)
                        ->default('erca')
                        ->required(),
                    TextInput::make('title')
                        ->label('Nombre del plan (opcional)')
                        ->placeholder('Ej. Planificación Unidad 2 - Ciencias')
                        ->maxLength(200),
                ])
                ->action(function (array $data, StudyPlanService $service): void {
                    /** @var User $user */
                    $user = auth()->user();
                    try {
                        $plan = $service->createPlan(
                            $user,
                            (int) $data['material_id'],
                            (string) ($data['methodology'] ?? 'erca'),
                            $data['title'] ?? null,
                        );
                        $this->openChat($plan->id);
                        Notification::make()
                            ->title('Sesión de planificación creada')
                            ->body('El agente preparó el resumen inicial del libro. Responde en el chat para elegir páginas o unidad.')
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('No se pudo iniciar el plan')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    private function availableDocuments(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return (new Practices($user))
            ->materials('questions')
            ->whereNull('materials.parse_job')
            ->where(function ($q): void {
                $q->whereNull('materials.usage_mode')
                    ->orWhere('materials.usage_mode', 'source_document');
            })
            ->orderByDesc('materials.id')
            ->get(['materials.id', 'materials.title', 'materials.page_count'])
            ->mapWithKeys(fn ($doc): array => [
                $doc->id => $doc->title.($doc->page_count ? " ({$doc->page_count} págs.)" : ''),
            ])
            ->all();
    }

    private function tableQuery(): Builder
    {
        /** @var User $user */
        $user = auth()->user();

        return StudyPlan::query()
            ->join('materials', 'materials.id', '=', 'study_plans.material_id')
            ->join('users', 'users.id', '=', 'study_plans.user_id')
            ->where('study_plans.institution_id', $user->institution_id)
            ->when($user->role === 'teacher', fn (Builder $q) => $q->where('study_plans.user_id', $user->id))
            ->select([
                'study_plans.*',
                'materials.title as book_title',
                'materials.page_count as book_pages',
                'users.name as author_name',
                DB::raw('(select count(*) from study_plan_messages where study_plan_messages.study_plan_id = study_plans.id) as messages_count'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Historial de planes de estudio')
            ->description('Cada registro conserva su propio chat conversacional, resumen validado y planificación estructurada por metodología.')
            ->query(fn (): Builder => $this->tableQuery())
            ->defaultSort('study_plans.id', 'desc')
            ->searchable()
            ->searchPlaceholder('Buscar por título, libro o docente…')
            ->columns([
                TextColumn::make('title')
                    ->label('Plan / Libro')
                    ->weight('semibold')
                    ->searchable(query: fn (Builder $q, string $search) => $q
                        ->orWhereRaw('lower(study_plans.title) like ?', ['%'.mb_strtolower($search).'%'])
                        ->orWhereRaw('lower(materials.title) like ?', ['%'.mb_strtolower($search).'%']))
                    ->description(fn (StudyPlan $record): string => 'Libro: '.($record->book_title ?? '—')),

                TextColumn::make('methodology')
                    ->label('Metodología')
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn (string $state): string => strtoupper($state)),

                TextColumn::make('page_start')
                    ->label('Alcance')
                    ->formatStateUsing(fn (StudyPlan $record): string => $record->page_start
                        ? "Págs. {$record->page_start}–".($record->page_end ?? $record->page_start)
                        : 'Por definir'),

                TextColumn::make('stage')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'plan_generated' => 'success',
                        'awaiting_summary_approval' => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'plan_generated' => 'Plan listo',
                        'awaiting_summary_approval' => 'Validando resumen',
                        default => 'Esperando páginas',
                    }),

                TextColumn::make('version')
                    ->label('Versión')
                    ->badge()
                    ->color('primary')
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? "v{$state}" : '—'),

                TextColumn::make('messages_count')
                    ->label('Mensajes')
                    ->numeric(),

                TextColumn::make('updated_at')
                    ->label('Actualizado')
                    ->since()
                    ->sortable(),
            ])
            ->actions([
                Tables\Actions\Action::make('open_chat')
                    ->label('Abrir chat')
                    ->icon('heroicon-o-chat-bubble-left-ellipsis')
                    ->color('primary')
                    ->action(fn (StudyPlan $record) => $this->openChat($record->id)),

                Tables\Actions\Action::make('view_json')
                    ->label('JSON')
                    ->icon('heroicon-o-code-bracket')
                    ->color('gray')
                    ->visible(fn (StudyPlan $record): bool => is_array($record->plan_json) && $record->plan_json !== [])
                    ->modalHeading(fn (StudyPlan $record): string => "JSON · {$record->title}")
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (StudyPlan $record): HtmlString => new HtmlString(
                        '<pre style="max-height:65vh;overflow:auto;padding:1rem;border-radius:0.5rem;background:#0f172a;color:#e2e8f0;font-size:12px;line-height:1.5;">'
                        .e(json_encode($record->plan_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))
                        .'</pre>'
                    )),

                Tables\Actions\Action::make('delete')
                    ->label('Eliminar')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (StudyPlan $record): void {
                        if ($this->activePlanId === $record->id) {
                            $this->closeChat();
                        }
                        $record->delete();
                        Notification::make()->title('Plan eliminado')->success()->send();
                    }),
            ])
            ->emptyStateHeading('Aún no hay planes de estudio')
            ->emptyStateDescription('Pulsa «Nuevo plan de estudio» para elegir un libro, conversar con el agente y generar tu planificación con metodología ERCA.');
    }

    public function openChat(int $planId): void
    {
        $plan = $this->findScopedPlan($planId);
        if (! $plan) {
            return;
        }
        $this->activePlanId = $plan->id;
        $this->chatInput = '';
        $this->sidebarTab = 'index';
        $this->dispatch('open-modal', id: 'study-plan-chat-modal');
    }

    public function closeChat(): void
    {
        $this->activePlanId = null;
        $this->chatInput = '';
        $this->dispatch('close-modal', id: 'study-plan-chat-modal');
    }

    public function useQuickPrompt(string $prompt): void
    {
        $this->chatInput = $prompt;
        $this->sendChatMessage();
    }

    public function sendChatMessage(): void
    {
        if (! $this->activePlanId) {
            return;
        }

        $plan = $this->findScopedPlan($this->activePlanId);
        if (! $plan) {
            return;
        }

        $message = trim($this->chatInput);
        if ($message === '') {
            return;
        }

        /** @var User $user */
        $user = auth()->user();

        try {
            $updatedPlan = app(StudyPlanService::class)->sendMessage($plan, $user, $message);
            $this->chatInput = '';
            $lastMsg = $updatedPlan->messages->last();
            if ($lastMsg && ! empty($lastMsg->meta['document_updated'])) {
                $this->sidebarTab = 'docs';
            } elseif ($lastMsg && ! empty($lastMsg->meta['plan_updated'])) {
                $this->sidebarTab = 'plan';
            }
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Error al procesar el mensaje')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function getActivePlanProperty(): ?StudyPlan
    {
        if (! $this->activePlanId) {
            return null;
        }

        return $this->findScopedPlan($this->activePlanId)?->load(['messages', 'material']);
    }

    /**
     * @return list<array{id: int, title: string, page_start: int, page_end: int, level: int}>
     */
    public function getActiveSectionsProperty(): array
    {
        $plan = $this->activePlan;
        if (! $plan) {
            return [];
        }

        return app(StudyPlanService::class)->loadSections((int) $plan->material_id);
    }

    private function findScopedPlan(int $planId): ?StudyPlan
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        return StudyPlan::query()
            ->where('id', $planId)
            ->where('institution_id', $user->institution_id)
            ->when($user->role === 'teacher', fn (Builder $q) => $q->where('user_id', $user->id))
            ->first();
    }
}
