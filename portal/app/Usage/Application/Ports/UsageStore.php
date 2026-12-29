<?php

namespace App\Usage\Application\Ports;

interface UsageStore
{
    public function insert(array $entry): int;
}
