<?php

namespace App\Practice\Application\Ports;

interface PracticeCatalog
{
    public function template(int $id): ?object;

    public function groupOptions(): array;

    public function resolveGroupId(mixed $groupId = null): ?int;

    public function studentGroupOptions(): array;

    public function materials(string $kind): object;

    public function virtualQuestionnaires(): object;

    public function exams(): object;

    public function links(): object;
}
