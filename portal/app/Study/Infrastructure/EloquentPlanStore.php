<?php

namespace App\Study\Infrastructure;

use App\Models\StudyPlan;
use App\Models\StudyPlanMessage;
use App\Services\ApiUsageLogger;
use App\Study\Application\Ports\PlanStore;
use Illuminate\Support\Facades\DB;

final readonly class EloquentPlanStore implements PlanStore
{
    public function __construct(private ApiUsageLogger $logger) {}

    public function source(int $institution, int $id): ?object
    {
        return DB::table('materials')->where('institution_id', $institution)->where('id', $id)->first();
    }

    public function chunksBetween(int $materialId, int $start, int $end): iterable
    {
        return DB::table('book_chunks')->where('material_id', $materialId)
            ->whereBetween('page_number', [$start, $end])->orderBy('position')
            ->select('page_number', 'content')->cursor();
    }

    public function passages(int $materialId): array
    {
        $chunks = DB::table('book_chunks')->where('material_id', $materialId)->orderBy('position');
        $stride = max(1, (int) ceil($chunks->count() / 512));

        return $chunks->select('page_number', 'content')->cursor()
            ->filter(fn ($row, $i) => $i % $stride === 0 && trim($row->content) !== '')
            ->take(512)->map(fn ($row) => ['page' => (int) $row->page_number, 'text' => mb_substr(trim($row->content), 0, 1200)])
            ->values()->all();
    }

    public function sample(int $materialId): string
    {
        return DB::table('book_chunks')->where('material_id', $materialId)->orderBy('position')->limit(5)->pluck('content')->implode("\n");
    }

    public function hasChunks(int $materialId): bool
    {
        return DB::table('book_chunks')->where('material_id', $materialId)->exists();
    }

    public function history(int $id): array
    {
        return StudyPlanMessage::where('study_plan_id', $id)->orderBy('id')->get(['role', 'content'])
            ->map(fn ($message) => ['role' => $message->role, 'content' => $message->content])->all();
    }

    public function create(object $user, object $source, int $materialId, string $planTitle, string $methodology, string $threadId, array $response): int
    {
        return DB::transaction(function () use ($user, $source, $materialId, $planTitle, $methodology, $threadId, $response): int {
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

            return $plan->id;
        });

    }

    public function commitTurn(object $snapshot, string $message, array $changes, string $reply, array $meta): void
    {
        DB::transaction(function () use ($snapshot, $message, $changes, $reply, $meta) {
            $plan = StudyPlan::where('institution_id', $snapshot->institution_id)->lockForUpdate()->findOrFail($snapshot->id);
            if ($plan->version !== $snapshot->version || $plan->total_tokens !== $snapshot->total_tokens) {
                throw new \RuntimeException('El plan cambió durante la consulta. Actualiza la conversación.');
            }
            $plan->messages()->create(['role' => 'user', 'content' => $message, 'meta' => ['stage' => $plan->stage], 'created_at' => now()]);
            $plan->forceFill($changes)->save();
            $plan->messages()->create(['role' => 'assistant', 'content' => $reply, 'meta' => $meta, 'created_at' => now()]);
        });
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

    /**
     * @return list<array{id: int, page_number: int, caption: string}>
     */
    public function loadAvailableImages(object $plan): array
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
     * @param  list<array<string, mixed>>  $logs
     */
    public function recordConsumptionLogs(array $logs, object $user, int $materialId, ?int $groupId): void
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
