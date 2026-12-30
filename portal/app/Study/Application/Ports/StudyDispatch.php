<?php

namespace App\Study\Application\Ports;

interface StudyDispatch
{
    public function enabled(): bool;

    public function start(object $user, object $source, string $title, array $payload): int;

    public function queueTurn(object $plan, object $user, array $payload): void;
}
