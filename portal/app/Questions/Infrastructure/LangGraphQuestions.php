<?php

namespace App\Questions\Infrastructure;

use App\Infrastructure\Http\CircuitBreaker;
use App\Questions\Application\GeneratedQuestions;
use App\Questions\Application\GenerationRequest;
use App\Questions\Application\Ports\QuestionGenerator;
use App\Services\ApiUsageLogger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

final readonly class LangGraphQuestions implements QuestionGenerator
{
    public function __construct(private CircuitBreaker $breaker, private ApiUsageLogger $logger) {}

    public function payload(GenerationRequest $request): array
    {
        $source = $request->source;
        $slice = $request->slice;
        $sectionTitles = $request->sectionTitles;
        $contextExcerpt = $request->contextExcerpt;
        $selectedTypes = $request->selectedTypes;
        $perType = $request->perType;
        $questionsByType = $request->questionsByType;
        $groupId = $request->groupId;
        $config = $request->config;
        $sourceId = (int) $source->id;
        $encodedImages = [];
        if (in_array('image_choice', $selectedTypes, true)) {
            foreach (array_slice($slice['images'], 0, 4) as $img) {
                if (! Storage::disk('local')->exists($img->storage_path)) {
                    continue;
                }
                $bytes = Storage::disk('local')->get($img->storage_path);
                if (! $bytes || strlen($bytes) > 4_000_000) {
                    continue;
                }
                $encodedImages[] = [
                    'id' => (int) $img->id,
                    'page_number' => (int) $img->page_number,
                    'filename' => (string) $img->filename,
                    'mime_type' => (string) ($img->mime_type ?: 'image/png'),
                    'data_base64' => base64_encode($bytes),
                ];
            }
        }

        return [
            'source_material_id' => $sourceId,
            'source_title' => (string) $source->title,
            'institution_id' => (int) $config['institution_id'],
            'group_id' => $groupId,
            'user_id' => (int) $config['user_id'],
            'page_start' => (int) $slice['page_start'],
            'page_end' => (int) $slice['page_end'],
            'section_titles' => $sectionTitles,
            'context_excerpt' => $contextExcerpt,
            'images' => $encodedImages,
            'question_types' => $selectedTypes,
            'questions_per_type' => min(10, $perType),
            'questions_by_type' => $questionsByType,
            'create_scenario' => (bool) ($config['create_scenario'] ?? false),
            'model_name' => (string) config('exam.gemini_model', 'gemini-2.5-flash'),
        ];
    }

    public function generate(GenerationRequest $request): GeneratedQuestions
    {
        $response = $this->breaker->execute('question-graph', fn () => Http::baseUrl((string) config('exam.agents_url'))
            ->withToken((string) config('exam.internal_token'))
            ->acceptJson()
            ->timeout(180)
            ->post('/graph/questions', $this->payload($request)));

        if (! $response->successful()) {
            $detail = (string) ($response->json('detail') ?: 'El servicio LangGraph en agents rechazó la ejecución.');
            throw new \RuntimeException($detail);
        }

        return $this->decode($request, $response->json() ?? []);
    }

    public function decode(GenerationRequest $request, array $payload): GeneratedQuestions
    {
        $config = $request->config;
        $groupId = $request->groupId;
        $sourceId = (int) $request->source->id;
        $runId = isset($payload['langsmith_run_id']) ? (string) $payload['langsmith_run_id'] : null;
        $logs = is_array($payload['consumption_logs'] ?? null) ? $payload['consumption_logs'] : [];

        foreach ($logs as $logEntry) {
            if (! is_array($logEntry)) {
                continue;
            }
            $this->logger->record([
                'institution_id' => (int) $config['institution_id'],
                'group_id' => $groupId,
                'user_id' => (int) $config['user_id'],
                'material_id' => $sourceId,
                'provider' => (string) ($logEntry['provider'] ?? 'gemini'),
                'model' => (string) ($logEntry['model'] ?? config('exam.gemini_model', 'gemini-2.5-flash')),
                'extracted_type' => (string) ($logEntry['extracted_type'] ?? 'LangGraph · Nodo'),
                'request_payload' => $logEntry['request_payload'] ?? null,
                'response_payload' => $logEntry['response_payload'] ?? null,
                'prompt_tokens' => (int) ($logEntry['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($logEntry['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($logEntry['total_tokens'] ?? 0),
                'duration_ms' => (int) ($logEntry['duration_ms'] ?? 0),
                'status' => (string) ($logEntry['status'] ?? 'succeeded'),
            ]);
        }

        $items = is_array($payload['items'] ?? null) ? array_slice($payload['items'], 0, 30) : [];
        if ($items === []) {
            throw new \RuntimeException('Ningún nodo de LangGraph generó preguntas válidas. Revisa Consumo API o LangSmith.');
        }

        $traces = is_array($payload['traces'] ?? null) ? $payload['traces'] : [];
        $totalTokens = (int) ($payload['total_tokens'] ?? 0);
        $examPlan = is_array($payload['exam_plan'] ?? null) ? $payload['exam_plan'] : null;

        $scenario = is_array($payload['scenario'] ?? null) ? $payload['scenario'] : null;

        return new GeneratedQuestions($items, $traces, $totalTokens, $examPlan, $scenario, $runId,
            (string) ($payload['langsmith_project'] ?? 'educate-ia'));
    }
}
