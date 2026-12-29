<?php

namespace App\Questions\Application\Ports;

use App\Questions\Application\GeneratedQuestions;
use App\Questions\Application\GenerationRequest;

interface QuestionGenerator
{
    public function generate(GenerationRequest $request): GeneratedQuestions;
}
