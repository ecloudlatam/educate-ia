<?php

namespace App\Usage\Application;

use App\Usage\Application\Ports\UsageRecorder;
use App\Usage\Application\Ports\UsageStore;
use App\Usage\Domain\Pricing;

class RecordUsage implements UsageRecorder
{
    public function __construct(private UsageStore $store) {}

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
            : Pricing::estimateCost($provider, $model, $promptTokens, $completionTokens, $creditsUsed);

        return $this->store->insert([
            'institution_id' => $entry['institution_id'] ?? null,
            'group_id' => $entry['group_id'] ?? null,
            'user_id' => $entry['user_id'] ?? null,
            'material_id' => $entry['material_id'] ?? null,
            'provider' => $provider,
            'model' => $model,
            'extracted_type' => mb_substr((string) $entry['extracted_type'], 0, 140),
            'request_payload' => $entry['request_payload'] ?? null,
            'response_payload' => $entry['response_payload'] ?? null,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'credits_used' => $creditsUsed,
            'estimated_cost_usd' => round($cost, 6),
            'duration_ms' => max(0, (int) ($entry['duration_ms'] ?? 0)),
            'status' => (string) ($entry['status'] ?? 'succeeded'),
        ]);
    }
}
