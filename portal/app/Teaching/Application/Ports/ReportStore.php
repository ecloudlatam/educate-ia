<?php

namespace App\Teaching\Application\Ports;

interface ReportStore
{
    public function report(object $user, array $filters): array;

    public function printable(object $user, int $material): ?object;

    public function study(object $user, int $planId, int $messageId): ?array;
}
