<?php

namespace App\Questions\Application;

final readonly class GeneratedQuestions
{
    public function __construct(public array $items, public array $traces, public int $totalTokens,
        public ?array $examPlan, public ?array $scenario, public ?string $runId = null, public ?string $project = null) {}
}
