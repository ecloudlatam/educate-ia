<?php

namespace App\Invitations\Domain;

final readonly class Invitation
{
    public function __construct(public int $id, public string $email, public string $name, public string $role, public string $token) {}
}
