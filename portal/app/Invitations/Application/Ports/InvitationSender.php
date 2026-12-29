<?php

namespace App\Invitations\Application\Ports;

use App\Invitations\Domain\Invitation;

interface InvitationSender
{
    public function configured(): bool;

    public function send(Invitation $invitation): bool;
}
