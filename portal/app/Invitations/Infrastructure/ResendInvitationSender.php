<?php

namespace App\Invitations\Infrastructure;

use App\Invitations\Application\Ports\InvitationSender;
use App\Invitations\Domain\Invitation;
use Resend\Client;

final class ResendInvitationSender implements InvitationSender
{
    public function configured(): bool
    {
        return config('services.resend.key') && config('services.resend.from');
    }

    public function send(Invitation $invitation): bool
    {
        try {
            $url = route('filament.'.$invitation->role.'.invitation', [$invitation->id, $invitation->token]);
            app(Client::class)->emails->send([
                'from' => config('services.resend.from'),
                'to' => [$invitation->email],
                'subject' => 'Activa tu cuenta de '.($invitation->role === 'teacher' ? 'académico' : 'representante').' en Educa IA',
                'text' => "Hola {$invitation->name}, usa este enlace para definir tu contraseña. El enlace vence en 24 horas.\n\n".$url,
            ]);
        } catch (\Throwable $exception) {
            logger()->warning('Resend no pudo enviar la invitación de activación.', ['error' => $exception::class]);

            return false;
        }

        return true;
    }
}
