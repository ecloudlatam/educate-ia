<?php

namespace App\Teaching\Infrastructure;

use App\Infrastructure\Http\CircuitBreaker;
use App\Teaching\Application\Ports\ExamMailer;
use Resend\Client;

final class ResendExamMailer implements ExamMailer
{
    public function configured(): bool
    {
        return config('services.resend.key') && config('services.resend.from');
    }

    public function send(string $email, string $url): bool
    {
        try {
            app(CircuitBreaker::class)->execute('resend', fn () => app(Client::class)->emails->send([
                'from' => config('services.resend.from'),
                'to' => [$email],
                'subject' => 'Tu evaluación oral',
                'text' => "Abre este enlace para dar tu evaluación oral. Vence en 48 horas.\n\n".$url,
            ]));
        } catch (\Throwable $exception) {
            logger()->warning('Resend no pudo enviar una invitación.', ['error' => $exception::class]);

            return false;
        }

        return true;
    }
}
