<?php

namespace App\Questions\Application\Ports;

use App\Questions\Application\GeneratedQuestions;
use App\Questions\Application\GenerationRequest;

interface QuestionStore
{
    public function source(int $institution, int $id): ?object;

    public function hasChunks(int $id): bool;

    /** @return array{material_id:int,scenario_material_id:?int} */
    public function save(GenerationRequest $request, GeneratedQuestions $result, string $body, string $expected): array;
}
