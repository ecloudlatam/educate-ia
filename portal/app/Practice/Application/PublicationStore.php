<?php

namespace App\Practice\Application;

use App\Practice\Domain\PracticePublication;

interface PublicationStore
{
    public function canPublish(): bool;

    public function hasExam(int $id): bool;

    public function hasGroup(int $id): bool;

    public function issue(PracticePublication $publication): string;
}
