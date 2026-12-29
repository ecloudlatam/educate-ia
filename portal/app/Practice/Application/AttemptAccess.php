<?php

namespace App\Practice\Application;

final readonly class AttemptAccess
{
    public function __construct(public int $attemptId, public string $token, public string $binding) {}
}
