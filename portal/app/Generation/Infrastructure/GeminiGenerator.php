<?php

namespace App\Generation\Infrastructure;

use App\Generation\Application\Ports\JsonGenerator;
use App\Generation\Domain\JsonOutput;
use App\Infrastructure\Http\CircuitBreaker;
use App\Usage\Application\Ports\UsageRecorder;
use Illuminate\Support\Facades\Http;

class GeminiGenerator implements JsonGenerator
{
    public function __construct(private CircuitBreaker $breaker, private UsageRecorder $usage) {}

    /**
     * Ejecuta una llamada estructurada a Gemini y registra siempre el consumo exacto de tokens en api_consumptions.
     *
     * @param  array{
     *     prompt: string,
     *     system?: string,
     *     schema?: array<string, mixed>,
     *     images?: list<array{mime_type: string, data_base64: string, label?: string}>,
     *     extracted_type: string,
     *     institution_id?: int|null,
     *     group_id?: int|null,
     *     user_id?: int|null,
     *     material_id?: int|null,
     *     model?: string|null,
     *     temperature?: float
     * }  $request
     * @return array{data: array<string, mixed>, prompt_tokens: int, completion_tokens: int, total_tokens: int, log_id: int}
     */
    public function generateJson(array $request): array
    {
        $apiKey = (string) config('exam.gemini_key');
        if ($apiKey === '') {
            throw new \RuntimeException('Configura GEMINI_API_KEY en el portal para ejecutar el grafo con Gemini.');
        }

        $model = (string) ($request['model'] ?? config('exam.gemini_model', 'gemini-2.5-flash'));
        $parts = [];

        foreach ($request['images'] ?? [] as $img) {
            if (! empty($img['label'])) {
                $parts[] = ['text' => (string) $img['label']];
            }
            $parts[] = [
                'inlineData' => [
                    'mimeType' => $img['mime_type'],
                    'data' => $img['data_base64'],
                ],
            ];
        }
        $parts[] = ['text' => $request['prompt']];

        $generationConfig = [
            'temperature' => $request['temperature'] ?? 0.25,
            'responseMimeType' => 'application/json',
        ];
        if (! empty($request['schema'])) {
            $generationConfig['responseSchema'] = $request['schema'];
        }

        $payload = [
            'contents' => [
                ['role' => 'user', 'parts' => $parts],
            ],
            'generationConfig' => $generationConfig,
        ];

        if (! empty($request['system'])) {
            $payload['systemInstruction'] = [
                'parts' => [['text' => (string) $request['system']]],
            ];
        }

        $sanitizedPayloadForLog = $this->sanitizeRequestForLog($payload);
        $startedAt = hrtime(true);
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent';

        try {
            $response = $this->breaker->execute('gemini', fn () => Http::timeout(90)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->post($url, $payload));
        } catch (\Throwable $error) {
            $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
            $this->usage->record([
                'institution_id' => $request['institution_id'] ?? null,
                'group_id' => $request['group_id'] ?? null,
                'user_id' => $request['user_id'] ?? null,
                'material_id' => $request['material_id'] ?? null,
                'provider' => 'gemini',
                'model' => $model,
                'extracted_type' => $request['extracted_type'],
                'request_payload' => $sanitizedPayloadForLog,
                'response_payload' => ['error' => $error->getMessage()],
                'duration_ms' => $durationMs,
                'status' => 'failed',
            ]);

            throw new \RuntimeException('No se pudo conectar con Gemini: '.$error->getMessage(), 0, $error);
        }

        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $rawBody = $response->json() ?? ['raw' => $response->body()];
        $usage = is_array($rawBody) ? ($rawBody['usageMetadata'] ?? []) : [];
        $promptTokens = (int) ($usage['promptTokenCount'] ?? 0);
        $completionTokens = (int) (($usage['candidatesTokenCount'] ?? 0) + ($usage['thoughtsTokenCount'] ?? 0));
        $totalTokens = (int) ($usage['totalTokenCount'] ?? ($promptTokens + $completionTokens));

        if (! $response->successful()) {
            $this->usage->record([
                'institution_id' => $request['institution_id'] ?? null,
                'group_id' => $request['group_id'] ?? null,
                'user_id' => $request['user_id'] ?? null,
                'material_id' => $request['material_id'] ?? null,
                'provider' => 'gemini',
                'model' => $model,
                'extracted_type' => $request['extracted_type'],
                'request_payload' => $sanitizedPayloadForLog,
                'response_payload' => $rawBody,
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens' => $totalTokens,
                'duration_ms' => $durationMs,
                'status' => 'failed',
            ]);

            throw new \RuntimeException('Gemini rechazó la solicitud (HTTP '.$response->status().').');
        }

        $textOutput = (string) data_get($rawBody, 'candidates.0.content.parts.0.text', '{}');
        $decoded = JsonOutput::decode($textOutput);
        $logId = $this->usage->record([
            'institution_id' => $request['institution_id'] ?? null,
            'group_id' => $request['group_id'] ?? null,
            'user_id' => $request['user_id'] ?? null,
            'material_id' => $request['material_id'] ?? null,
            'provider' => 'gemini',
            'model' => $model,
            'extracted_type' => $request['extracted_type'],
            'request_payload' => $sanitizedPayloadForLog,
            'response_payload' => [
                'parsed' => $decoded,
                'usageMetadata' => $usage,
            ],
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'duration_ms' => $durationMs,
            'status' => 'succeeded',
        ]);

        return [
            'data' => $decoded,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'log_id' => $logId,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizeRequestForLog(array $payload): array
    {
        if (! isset($payload['contents'][0]['parts']) || ! is_array($payload['contents'][0]['parts'])) {
            return $payload;
        }

        foreach ($payload['contents'][0]['parts'] as $idx => $part) {
            if (isset($part['inlineData']['data']) && is_string($part['inlineData']['data'])) {
                $approxBytes = (int) floor(strlen($part['inlineData']['data']) * 0.75);
                $payload['contents'][0]['parts'][$idx]['inlineData']['data'] = "[base64 imagen omitida en log · ~{$approxBytes} bytes]";
            }
        }

        return $payload;
    }
}
