<?php

namespace App\Invitations\Application;

final readonly class SendTestMail
{
    public function __construct(private Ports\DiagnosticMail $mail) {}

    public function execute(string $recipient): string
    {
        $recipient = trim($recipient);
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Ingresa un correo válido.');
        }

        return $this->mail->send($recipient);
    }
}
