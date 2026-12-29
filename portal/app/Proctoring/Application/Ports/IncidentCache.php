<?php

namespace App\Proctoring\Application\Ports;

interface IncidentCache
{
    public function read(string $key, mixed $default = null): mixed;

    public function write(string $key, mixed $value, int $ttlSeconds): void;
}
