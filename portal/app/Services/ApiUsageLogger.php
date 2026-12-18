<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ApiUsageLogger
{
    /**
     * @param  array{
     *     institution_id?: int|null,
     *     group_id?: int|null,
     *     user_id?: int|null,
     *     material_id?: int|null,
     *     provider: string,
     *     model?: string|null,
     *     extracted_type: string,
     *     request_payload?: mixed,
     *     response_payload?: mixed,
     *     prompt_tokens?: int,
     *     completion_tokens?: int,
     *     total_tokens?: int,
     *     credits_used?: int,
     *     estimated_cost_usd?: float|null,
     *     duration_ms?: int,
     *     status?: string
     * }  $entry
     */
    public function record(array $entry): int
    {
        $provider = (string) $entry['provider'];
        $model = isset($entry['model']) ? (string) $entry['model'] : null;
        $promptTokens = max(0, (int) ($entry['prompt_tokens'] ?? 0));
        $completionTokens = max(0, (int) ($entry['completion_tokens'] ?? 0));
        $totalTokens = max($promptTokens + $completionTokens, (int) ($entry['total_tokens'] ?? 0));
        $creditsUsed = max(0, (int) ($entry['credits_used'] ?? 0));

        $cost = array_key_exists('estimated_cost_usd', $entry) && $entry['estimated_cost_usd'] !== null
            ? (float) $entry['estimated_cost_usd']
            : $this->estimateCost($provider, $model, $promptTokens, $completionTokens, $creditsUsed);

        return (int) DB::table('api_consumptions')->insertGetId([
            'institution_id' => $entry['institution_id'] ?? auth()->user()?->institution_id,
            'group_id' => $entry['group_id'] ?? null,
            'user_id' => $entry['user_id'] ?? auth()->id(),
            'material_id' => $entry['material_id'] ?? null,
            'provider' => $provider,
            'model' => $model,
            'extracted_type' => mb_substr((string) $entry['extracted_type'], 0, 140),
            'request_payload' => $this->serializePayload($entry['request_payload'] ?? null),
            'response_payload' => $this->serializePayload($entry['response_payload'] ?? null),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'credits_used' => $creditsUsed,
            'estimated_cost_usd' => round($cost, 6),
            'duration_ms' => max(0, (int) ($entry['duration_ms'] ?? 0)),
            'status' => (string) ($entry['status'] ?? 'succeeded'),
            'created_at' => now(),
        ]);
    }

    public static function llamaCreditsPerPage(string $tier): int
    {
        return match ($tier) {
            'fast' => 1,
            'cost_effective' => 3,
            'agentic_plus' => 25,
            default => 10,
        };
    }

    private function estimateCost(string $provider, ?string $model, int $promptTokens, int $completionTokens, int $creditsUsed): float
    {
        if ($provider === 'llamaparse') {
            return $creditsUsed * 0.00125;
        }

        if ($provider === 'gemini') {
            $isPro = $model !== null && str_contains(strtolower($model), 'pro');
            $inputRate = $isPro ? 1.25 : 0.30;
            $outputRate = $isPro ? 10.00 : 2.50;

            return (($promptTokens / 1_000_000) * $inputRate) + (($completionTokens / 1_000_000) * $outputRate);
        }

        return 0.0;
    }

    private function serializePayload(mixed $payload): ?string
    {
        if ($payload === null || $payload === '') {
            return null;
        }

        $text = is_string($payload)
            ? $payload
            : (json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '');

        if (mb_strlen($text) > 120000) {
            return mb_substr($text, 0, 120000)."\n… [truncado]";
        }

        return $text;
    }
}
