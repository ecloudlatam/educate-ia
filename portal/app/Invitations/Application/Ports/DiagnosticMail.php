<?php

namespace App\Invitations\Application\Ports;

interface DiagnosticMail
{
    public function send(string $recipient): string;
}
