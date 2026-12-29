<?php

namespace App\Study\Application\Ports;

interface StudyImages
{
    public function embedded(array $imageIds, int $materialId): array;
}
