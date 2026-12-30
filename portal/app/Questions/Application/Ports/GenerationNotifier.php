<?php

namespace App\Questions\Application\Ports;

interface GenerationNotifier
{
    public function notify(
        int $institutionId,
        int $userId,
        int $generationId,
        string $status,
        string $title,
        ?int $materialId = null,
    ): void;
}
