<?php

namespace App\Access\Application\Ports;

interface SuperuserAccounts
{
    public function exists(string $email): bool;

    public function create(string $name, string $email, #[\SensitiveParameter] string $password): void;
}
