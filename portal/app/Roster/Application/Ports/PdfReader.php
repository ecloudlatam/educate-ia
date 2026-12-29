<?php

namespace App\Roster\Application\Ports;

interface PdfReader
{
    public function students(string $bytes, string $name, ?int $institutionId, ?int $groupId, ?int $userId): array;
}
