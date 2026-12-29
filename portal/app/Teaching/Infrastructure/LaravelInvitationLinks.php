<?php

namespace App\Teaching\Infrastructure;

use App\Teaching\Application\Ports\InvitationLinks;

final class LaravelInvitationLinks implements InvitationLinks
{
    public function url(string $token): string
    {
        return route('oral.show', $token);
    }

    public function now(): int
    {
        return now()->timestamp;
    }
}
