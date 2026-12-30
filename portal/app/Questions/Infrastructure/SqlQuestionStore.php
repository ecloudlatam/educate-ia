<?php

namespace App\Questions\Infrastructure;

use App\Questions\Application\GeneratedQuestions;
use App\Questions\Application\GenerationRequest;
use App\Questions\Application\Ports\QuestionStore;
use App\Services\TeachingExamples;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SqlQuestionStore implements QuestionStore
{
    public function source(int $institution, int $id): ?object
    {
        return DB::table('materials')->where('institution_id', $institution)->where('id', $id)->first();
    }

    public function hasChunks(int $id): bool
    {
        return DB::table('book_chunks')->where('material_id', $id)->exists();
    }

    public function save(GenerationRequest $request, GeneratedQuestions $result, string $body, string $expected): array
    {
        return DB::transaction(function () use ($request, $result, $body, $expected) {
            $config = $request->config;
            $groupId = $request->groupId;
            $newMaterialId = $this->persistGeneratedQuestionnaire($request, $result, $body, $expected);

            $scenarioMaterialId = null;
            $scenarioData = $result->scenario;
            if (! empty($config['create_scenario']) && $scenarioData && ! empty($scenarioData['body'])) {
                $scenarioMaterialId = $this->persistGeneratedScenario(
                    institutionId: (int) $config['institution_id'],
                    groupId: $groupId,
                    userId: (int) $config['user_id'],
                    baseTitle: trim((string) $config['title']),
                    scenarioBody: (string) $scenarioData['body'],
                    scenarioGoal: (string) ($scenarioData['goal'] ?? ''),
                );
            }

            if (isset($config['generation_id'])) {
                $completed = DB::table('question_generations')->where('id', $config['generation_id'])
                    ->where('status', 'running')->where('user_id', $config['user_id'])->where('institution_id', $config['institution_id'])
                    ->update(['active_key' => null, 'status' => 'completed', 'material_id' => $newMaterialId, 'updated_at' => now()]);
                throw_unless($completed, new \RuntimeException('La solicitud de generación dejó de estar activa.'));
            }

            return ['material_id' => $newMaterialId, 'scenario_material_id' => $scenarioMaterialId];
        });
    }

    private function persistGeneratedQuestionnaire(GenerationRequest $request, GeneratedQuestions $result, string $body, string $expected): int
    {
        $slice = $request->slice;
        $sourceId = (int) $request->source->id;
        $materialTitle = trim((string) $request->config['title']);
        $referenceDoc = mb_strlen($slice['text']) > 60000
            ? mb_substr($slice['text'], 0, 60000)
            : $slice['text'];

        return (int) DB::table('materials')->insertGetId([
            'institution_id' => (int) $request->config['institution_id'],
            'group_id' => $request->groupId,
            'user_id' => (int) $request->config['user_id'],
            'kind' => 'questions',
            'usage_mode' => $request->usageMode,
            'title' => $materialTitle,
            'body' => $body,
            'expected' => $expected,
            'document' => $referenceDoc,
            'page_count' => max(1, (int) $slice['page_end'] - (int) $slice['page_start'] + 1),
            'images_count' => count($slice['images']),
            'details' => json_encode([
                'title' => $materialTitle,
                'body' => $body,
                'source_material_id' => $sourceId,
                'page_range' => [$slice['page_start'], $slice['page_end']],
                'sections' => $request->sectionTitles,
                'exam_plan' => $result->examPlan,
                'langsmith_run_id' => $result->runId,
                'langsmith_project' => $result->project,
                'graph_items' => $result->items,
                'graph_traces' => $result->traces,
            ], JSON_THROW_ON_ERROR),
            'parse_options' => json_encode([
                'generated_by_graph' => true,
                'engine' => $result->runId !== null ? 'langgraph' : 'local_fallback',
                'langsmith_run_id' => $result->runId,
                'langsmith_project' => $result->project,
                'source_material_id' => $sourceId,
                'page_start' => $slice['page_start'],
                'page_end' => $slice['page_end'],
                'question_types' => $request->selectedTypes,
                'total_tokens' => $result->totalTokens,
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function persistGeneratedScenario(
        int $institutionId,
        ?int $groupId,
        int $userId,
        string $baseTitle,
        string $scenarioBody,
        string $scenarioGoal,
    ): int {
        $scenarioTitle = Str::limit('Escenario · '.$baseTitle, 145, '');
        $data = [
            'title' => $scenarioTitle,
            'body' => mb_substr(trim($scenarioBody), 0, 2800),
            'goal' => mb_substr(trim($scenarioGoal), 0, 480),
        ];
        $compiledBody = TeachingExamples::content($data);

        return (int) DB::table('materials')->insertGetId([
            'institution_id' => $institutionId,
            'group_id' => $groupId,
            'user_id' => $userId,
            'kind' => 'scenario',
            'title' => $scenarioTitle,
            'body' => $compiledBody,
            'details' => json_encode($data, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
