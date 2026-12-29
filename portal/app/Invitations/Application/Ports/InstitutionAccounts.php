<?php

namespace App\Invitations\Application\Ports;

use App\Models\User;

interface InstitutionAccounts
{
    public function representative(array $data): User;
}
