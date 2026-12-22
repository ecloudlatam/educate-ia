<?php

namespace App\Services;

use App\Models\StudyPlan;
use App\Models\StudyPlanMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class StudyPlanService
{
    public const METHODOLOGIES = [
        'erca' => 'ERCA (Experiencia, Reflexión, Conceptualización, Aplicación)',
    ];

    public function __construct(
        private BookIndexer $indexer,
        private ApiUsageLogger $logger,
    ) {}

    public function createPlan(User $user, int $materialId, string $methodology = 'erca', ?string $title = null): StudyPlan
    {
        if (! isset(self::METHODOLOGIES[$methodology])) {
            $methodology = 'erca';
        }

        $source = DB::table('materials')
            ->where('institution_id', $user->institution_id)
            ->where('id', $materialId)
            ->first();

        if (! $source || $source->kind !== 'questions' || $source->parse_job || ! in_array($source->usage_mode, [null, 'source_document'], true)) {
            throw new \RuntimeException('No se encontró el documento fuente en tu biblioteca.');
        }

        $this->ensureIndexed($materialId, $source);

        $sections = $this->loadSections($materialId);
        $pageCount = max(1, (int) ($source->page_count ?? 1));
        $sampleSlice = $this->indexer->slice($materialId, [], 1, min($pageCount, 8));
        $sampleExcerpt = trim((string) ($sampleSlice['text'] ?? ''));
        if ($sampleExcerpt === '') {
            $sampleExcerpt = $this->indexer->hasAnalysis($materialId)
                ? DB::table('book_chunks')->where('material_id', $materialId)->orderBy('position')->limit(5)->pluck('content')->implode("\n")
                : mb_substr(trim((string) ($source->document ?: $source->body)), 0, 12000);
        }

        $threadId = 'study-plan-'.Str::uuid()->toString();

        $response = $this->postToAgents('/graph/study-plan/overview', [
            'material_id' => $materialId,
            'book_title' => (string) $source->title,
            'methodology' => $methodology,
            'page_count' => $pageCount,
            'sections' => $sections,
            'sample_excerpt' => $sampleExcerpt,
            'thread_id' => $threadId,
            'model_name' => config('exam.gemini_model'),
        ]);

        $planTitle = trim((string) $title) !== ''
            ? mb_substr(trim((string) $title), 0, 200)
            : mb_substr('Plan '.strtoupper($methodology).' · '.$source->title, 0, 200);

        $plan = DB::transaction(function () use ($user, $source, $materialId, $planTitle, $methodology, $threadId, $response): StudyPlan {
            $plan = StudyPlan::create([
                'institution_id' => $user->institution_id,
                'group_id' => $source->group_id ?? null,
                'user_id' => $user->id,
                'material_id' => $materialId,
                'title' => $planTitle,
                'methodology' => $methodology,
                'stage' => (string) ($response['stage'] ?? 'awaiting_scope'),
                'thread_id' => (string) ($response['thread_id'] ?? $threadId),
                'book_summary' => (string) ($response['book_summary'] ?? ''),
                'total_tokens' => (int) ($response['total_tokens'] ?? 0),
            ]);

            StudyPlanMessage::create([
                'study_plan_id' => $plan->id,
                'role' => 'assistant',
                'content' => (string) ($response['assistant_message'] ?? 'Hola, indícame qué unidad o rango de páginas deseas planificar.'),
                'meta' => [
                    'stage' => $plan->stage,
                    'langsmith_run_id' => $response['langsmith_run_id'] ?? null,
                    'tokens' => (int) ($response['total_tokens'] ?? 0),
                ],
                'created_at' => now(),
            ]);

            return $plan;
        });

        $this->recordConsumptionLogs($response['consumption_logs'] ?? [], $user, $materialId, $source->group_id ?? null);

        return $plan->fresh(['messages', 'material']);
    }

    public function sendMessage(StudyPlan $plan, User $user, string $userMessage): StudyPlan
    {
        $cleanMessage = trim($userMessage);
        if ($cleanMessage === '') {
            throw new \RuntimeException('Escribe un mensaje para continuar la conversación.');
        }

        $source = DB::table('materials')
            ->where('institution_id', $user->institution_id)
            ->where('id', $plan->material_id)
            ->first();

        if (! $source) {
            throw new \RuntimeException('El libro asociado a este plan ya no está disponible.');
        }

        $this->ensureIndexed((int) $plan->material_id, $source);

        $history = $plan->messages()
            ->get(['role', 'content'])
            ->map(fn (StudyPlanMessage $m) => ['role' => $m->role, 'content' => $m->content])
            ->values()
            ->all();

        StudyPlanMessage::create([
            'study_plan_id' => $plan->id,
            'role' => 'user',
            'content' => $cleanMessage,
            'meta' => ['stage' => $plan->stage],
            'created_at' => now(),
        ]);

        $sections = $this->loadSections((int) $plan->material_id);
        $pageCount = max(1, (int) ($source->page_count ?? 1));
        $sliceExcerpt = $this->resolveCurrentSliceText($plan);
        $availableImages = $this->loadAvailableImages($plan);

        $basePayload = [
            'material_id' => (int) $plan->material_id,
            'book_title' => (string) $source->title,
            'methodology' => (string) $plan->methodology,
            'stage' => (string) $plan->stage,
            'page_count' => $pageCount,
            'sections' => $sections,
            'page_start' => $plan->page_start,
            'page_end' => $plan->page_end,
            'section_ids' => $plan->section_ids ?? [],
            'book_summary' => (string) ($plan->book_summary ?? ''),
            'scope_summary' => (string) ($plan->scope_summary ?? ''),
            'slice_excerpt' => $sliceExcerpt,
            'current_plan' => $plan->plan_json,
            'available_images' => $availableImages,
            'history' => $history,
            'user_message' => $cleanMessage,
            'resolved_scope' => false,
            'thread_id' => (string) $plan->thread_id,
            'model_name' => config('exam.gemini_model'),
        ];

        $response = $this->postToAgents('/graph/study-plan/turn', $basePayload);
        $this->recordConsumptionLogs($response['consumption_logs'] ?? [], $user, (int) $plan->material_id, $plan->group_id);
        $turnTokens = (int) ($response['total_tokens'] ?? 0);

        $resolvedPageStart = $plan->page_start;
        $resolvedPageEnd = $plan->page_end;
        $resolvedSectionIds = $plan->section_ids ?? [];

        if (($response['action'] ?? 'reply') === 'fetch_scope') {
            $reqPageStart = isset($response['page_start']) ? (int) $response['page_start'] : null;
            $reqPageEnd = isset($response['page_end']) ? (int) $response['page_end'] : null;
            $reqSectionIds = array_values(array_map('intval', $response['section_ids'] ?? []));

            $slice = $this->indexer->slice(
                (int) $plan->material_id,
                $reqSectionIds,
                $reqPageStart,
                $reqPageEnd,
            );

            $sliceText = trim((string) ($slice['text'] ?? ''));
            if ($sliceText === '') {
                StudyPlanMessage::create([
                    'study_plan_id' => $plan->id,
                    'role' => 'assistant',
                    'content' => 'No encontré contenido indexado en ese rango de páginas o unidad. Revisa el índice del libro e indícame otro rango.',
                    'meta' => ['stage' => $plan->stage, 'tokens' => $turnTokens],
                    'created_at' => now(),
                ]);

                $plan->increment('total_tokens', $turnTokens);

                return $plan->fresh(['messages', 'material']);
            }

            $resolvedPageStart = (int) ($slice['page_start'] ?? $reqPageStart ?? 1);
            $resolvedPageEnd = (int) ($slice['page_end'] ?? $reqPageEnd ?? $resolvedPageStart);
            $resolvedSectionIds = $reqSectionIds;

            $secondPayload = [
                ...$basePayload,
                'page_start' => $resolvedPageStart,
                'page_end' => $resolvedPageEnd,
                'section_ids' => $resolvedSectionIds,
                'slice_excerpt' => $sliceText,
                'resolved_scope' => true,
            ];

            $response = $this->postToAgents('/graph/study-plan/turn', $secondPayload);
            $this->recordConsumptionLogs($response['consumption_logs'] ?? [], $user, (int) $plan->material_id, $plan->group_id);
            $turnTokens += (int) ($response['total_tokens'] ?? 0);
        }

        $planUpdated = (bool) ($response['plan_updated'] ?? false);
        $newPlanJson = $response['plan_json'] ?? null;
        $documentUpdated = (bool) ($response['document_updated'] ?? false);
        $generatedDocument = is_array($response['generated_document'] ?? null) ? $response['generated_document'] : null;

        DB::transaction(function () use (
            $plan,
            $response,
            $resolvedPageStart,
            $resolvedPageEnd,
            $resolvedSectionIds,
            $planUpdated,
            $newPlanJson,
            $documentUpdated,
            $generatedDocument,
            $turnTokens
        ): void {
            $updates = [
                'stage' => (string) ($response['stage'] ?? $plan->stage),
                'page_start' => $resolvedPageStart,
                'page_end' => $resolvedPageEnd,
                'section_ids' => $resolvedSectionIds ?: null,
                'scope_summary' => (string) ($response['scope_summary'] ?? $plan->scope_summary ?? ''),
                'total_tokens' => (int) $plan->total_tokens + $turnTokens,
            ];

            if ($planUpdated && is_array($newPlanJson)) {
                $updates['plan_json'] = $newPlanJson;
                $updates['version'] = (int) $plan->version + 1;
            }

            $plan->forceFill($updates)->save();

            $meta = [
                'stage' => $plan->stage,
                'intent' => $response['intent'] ?? null,
                'plan_updated' => $planUpdated,
                'document_updated' => $documentUpdated,
                'version' => $plan->version,
                'langsmith_run_id' => $response['langsmith_run_id'] ?? null,
                'tokens' => $turnTokens,
            ];
            if ($documentUpdated && $generatedDocument !== null) {
                $meta['document'] = $generatedDocument;
            }

            StudyPlanMessage::create([
                'study_plan_id' => $plan->id,
                'role' => 'assistant',
                'content' => (string) ($response['assistant_message'] ?? ''),
                'meta' => $meta,
                'created_at' => now(),
            ]);
        });

        return $plan->fresh(['messages', 'material']);
    }

    /**
     * @return list<array{id: int, title: string, page_start: int, page_end: int, level: int}>
     */
    public function loadSections(int $materialId): array
    {
        return DB::table('book_sections')
            ->where('material_id', $materialId)
            ->orderBy('position')
            ->get(['id', 'title', 'page_start', 'page_end', 'level'])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'title' => (string) $row->title,
                'page_start' => (int) $row->page_start,
                'page_end' => (int) $row->page_end,
                'level' => (int) $row->level,
            ])
            ->values()
            ->all();
    }

    private function ensureIndexed(int $materialId, object $source): void
    {
        if (! $this->indexer->hasAnalysis($materialId) && ! DB::table('book_chunks')->where('material_id', $materialId)->exists()) {
            $seedText = trim((string) ($source->document ?: $source->body));
            if ($seedText !== '') {
                $this->indexer->indexPlainText($materialId, $seedText);
            }
        }
    }

    private function resolveCurrentSliceText(StudyPlan $plan): string
    {
        if ($plan->page_start === null && empty($plan->section_ids)) {
            return '';
        }

        $slice = $this->indexer->slice(
            (int) $plan->material_id,
            array_values(array_map('intval', $plan->section_ids ?? [])),
            $plan->page_start,
            $plan->page_end,
        );

        return trim((string) ($slice['text'] ?? ''));
    }

    /**
     * @return list<array{id: int, page_number: int, caption: string}>
     */
    private function loadAvailableImages(StudyPlan $plan): array
    {
        if ($plan->page_start === null) {
            return [];
        }

        $end = $plan->page_end ?? $plan->page_start;

        return DB::table('book_images')
            ->where('material_id', (int) $plan->material_id)
            ->whereBetween('page_number', [(int) $plan->page_start, (int) $end])
            ->orderBy('page_number')
            ->orderBy('id')
            ->limit(24)
            ->get(['id', 'page_number', 'caption'])
            ->map(fn ($img) => [
                'id' => (int) $img->id,
                'page_number' => (int) $img->page_number,
                'caption' => (string) ($img->caption ?? ''),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postToAgents(string $path, array $payload): array
    {
        $baseUrl = rtrim((string) config('exam.agents_url'), '/');
        $token = (string) config('exam.internal_token');

        if ($baseUrl === '' || $token === '') {
            throw new \RuntimeException('Configura AGENTS_URL e INTERNAL_API_TOKEN para usar el agente de planes de estudio.');
        }

        $response = Http::baseUrl($baseUrl)
            ->withToken($token)
            ->acceptJson()
            ->timeout(90)
            ->post($path, $payload);

        if (! $response->successful()) {
            $detail = $response->json('detail');
            throw new \RuntimeException(
                is_string($detail) && $detail !== ''
                    ? $detail
                    : 'El servicio de agentes devolvió un error (HTTP '.$response->status().').'
            );
        }

        return $response->json() ?? [];
    }

    /**
     * @param  list<array<string, mixed>>  $logs
     */
    private function recordConsumptionLogs(array $logs, User $user, int $materialId, ?int $groupId): void
    {
        foreach ($logs as $log) {
            if (! is_array($log)) {
                continue;
            }
            $this->logger->record([
                'institution_id' => $user->institution_id,
                'group_id' => $groupId,
                'user_id' => $user->id,
                'material_id' => $materialId,
                'provider' => (string) ($log['provider'] ?? 'gemini'),
                'model' => isset($log['model']) ? (string) $log['model'] : null,
                'extracted_type' => (string) ($log['extracted_type'] ?? 'LangGraph · Plan Estudio'),
                'request_payload' => $log['request_payload'] ?? null,
                'response_payload' => $log['response_payload'] ?? null,
                'prompt_tokens' => (int) ($log['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($log['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($log['total_tokens'] ?? 0),
                'duration_ms' => (int) ($log['duration_ms'] ?? 0),
                'status' => (string) ($log['status'] ?? 'succeeded'),
            ]);
        }
    }
}
