<?php

namespace App\Access\Application\Ports;

interface ActivationStore
{
    public function find(?string $id, bool $lock): object;

    public function valid(object $account, string $token): bool;

    public function transaction(callable $work): void;

    public function complete(object $representative, #[\SensitiveParameter] string $password): void;
}
