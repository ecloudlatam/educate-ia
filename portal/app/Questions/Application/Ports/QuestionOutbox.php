<?php

namespace App\Questions\Application\Ports;

use App\Questions\Application\GenerationRequest;

interface QuestionOutbox
{
    public function enabled(): bool;

    public function stage(GenerationRequest $request): void;
}
