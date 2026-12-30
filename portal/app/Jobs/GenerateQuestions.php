<?php

namespace App\Jobs;

use App\Questions\Application\ProcessQuestionGeneration;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class GenerateQuestions implements ShouldQueue
{
    use Queueable;

    // Avoid repeating a billable request after an ambiguous provider failure.
    public int $tries = 1;

    public int $timeout = 350;

    public bool $failOnTimeout = true;

    public function __construct(public int $generationId, private array $config) {}

    public function handle(ProcessQuestionGeneration $generate): void
    {
        $generate->execute($this->generationId, $this->config);
    }

    public function failed(?Throwable $exception): void
    {
        app(ProcessQuestionGeneration::class)->failed($this->generationId, $this->config);
    }
}
