<?php

namespace App\Practice\Domain;

final readonly class PracticePublication
{
    public function __construct(public int $examId, public int $hours, public ?int $groupId) {}

    public function validDuration(): bool
    {
        return $this->hours >= 1 && $this->hours <= 8760;
    }
}
