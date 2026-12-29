<?php

namespace App\Practice\Application;

final readonly class VerifyIdentity
{
    public function __construct(private IdentityLookup $lookup) {}

    /** @throws IdentityUnavailable */
    public function execute(string $number): ?string
    {
        $identity = $this->lookup->find($number);

        return $identity?->matches($number) ? trim($identity->name) : null;
    }
}
