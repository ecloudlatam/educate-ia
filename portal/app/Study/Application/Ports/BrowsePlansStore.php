<?php

namespace App\Study\Application\Ports;

interface BrowsePlansStore
{
    public function documents(): array;

    public function table(): object;

    public function find(int $planId, bool $withContent = false): ?object;

    public function remove(int $id): void;

    public function searchPlan(object $q, string $search): object;
}
