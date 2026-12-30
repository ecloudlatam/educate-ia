<?php

namespace App\Questions\Infrastructure;

use App\Events\QuestionGenerationUpdated;
use App\Questions\Application\Ports\GenerationNotifier;
use Throwable;

final class BroadcastGenerationNotifier implements GenerationNotifier
{
    public function notify(
        int $institutionId,
        int $userId,
        int $generationId,
        string $status,
        string $title,
        ?int $materialId = null,
    ): void {
        try {
            QuestionGenerationUpdated::dispatch(
                $institutionId,
                $userId,
                $generationId,
                $status,
                $title,
                $materialId,
            );
        } catch (Throwable $error) {
            report($error);
        }
    }
}
