<?php

namespace App\Practice\Application;

use App\Practice\Domain\LinkStatus;

final class FindActiveLink
{
    public function __construct(private Ports\LinkStore $store) {}

    public function execute(string $token, int $now): object
    {
        $link = $this->store->byHash(hash('sha256', $token));

        return LinkStatus::check($link, $now) ?? $link;
    }
}
