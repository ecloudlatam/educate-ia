<?php

namespace App\Invitations\Domain;

enum InvitationStatus
{
    case Unconfigured;
    case Active;
    case Throttled;
    case Failed;
    case Sent;
}
