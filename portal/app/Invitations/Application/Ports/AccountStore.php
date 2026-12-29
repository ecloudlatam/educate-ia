<?php

namespace App\Invitations\Application\Ports;

use App\Invitations\Domain\Invitation;
use App\Invitations\Domain\InvitationStatus;

interface AccountStore
{
    public function create(array $attributes, ?array $permissions): int;

    public function issue(int $id): Invitation|InvitationStatus;
}
