<?php

namespace App\Study\Application\Ports;

interface PlanningAgent
{
    public function overview(array $payload): array;

    public function turn(array $payload): array;
}
