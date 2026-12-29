<?php

namespace App\Practice\Application;

use App\Practice\Domain\Identity;

interface IdentityLookup
{
    /** @throws IdentityUnavailable */
    public function find(string $number): ?Identity;
}
