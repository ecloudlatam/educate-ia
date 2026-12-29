<?php

namespace App\Invitations\Infrastructure;

use App\Invitations\Application\Ports\DiagnosticMail;
use Resend\Client;
use Resend\Exceptions\ErrorException;

final class ResendDiagnosticMail implements DiagnosticMail
{
    public function send(string $recipient): string
    {
        $sender = config('services.resend.from');
        if (! filled(config('services.resend.key')) || ! filled($sender)) {
            throw new \DomainException('Configura RESEND_API_KEY y RESEND_FROM.');
        }
        try {
            $email = app(Client::class)->emails->send([
                'from' => $sender,
                'to' => [$recipient],
                'subject' => 'Educa IA - Prueba de correo',
                'text' => 'Mensaje de diagnóstico de la configuración de correo de Educa IA.',
            ]);
        } catch (ErrorException $exception) {
            throw new \DomainException($exception->getErrorType().' - '.$exception->getErrorMessage(), 0, $exception);
        } catch (\Exception $exception) {
            throw new \DomainException('Falló la conexión con Resend ('.class_basename($exception).').', 0, $exception);
        }

        return $email->id;
    }
}
