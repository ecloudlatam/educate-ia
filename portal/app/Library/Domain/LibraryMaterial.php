<?php

namespace App\Library\Domain;

final readonly class LibraryMaterial
{
    public function __construct(public int $id, private bool $hasStudyPlans) {}

    public function canBeDeleted(): bool
    {
        return ! $this->hasStudyPlans;
    }
}
