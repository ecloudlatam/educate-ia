<?php

namespace App\Teaching\Application\Ports;

interface ExamMailer
{
    public function configured(): bool;

    public function send(string $email, string $url): bool;
}
