<?php

namespace App\Teaching\Application\Ports;

interface InvitationLinks
{
    public function url(string $token): string;

    public function now(): int;
}
