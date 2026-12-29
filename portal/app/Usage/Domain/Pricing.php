<?php

namespace App\Usage\Domain;

final class Pricing
{
    public static function llamaCreditsPerPage(string $tier): int
    {
        return match ($tier) {
            'fast' => 1,
            'cost_effective' => 3,
            'agentic_plus' => 25,
            default => 10,
        };
    }

    public static function estimateCost(string $provider, ?string $model, int $promptTokens, int $completionTokens, int $creditsUsed): float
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
}
