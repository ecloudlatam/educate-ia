<?php

namespace App\Practice\Application\Ports;

interface LinkStore
{
    public function byHash(string $hash): ?object;
}
