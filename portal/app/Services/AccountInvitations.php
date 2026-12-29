<?php

namespace App\Services;

use App\Invitations\Application\ManageInvitations;
use App\Invitations\Domain\InvitationStatus;
use App\Models\User;

final readonly class AccountInvitations
{
    public function __construct(private ManageInvitations $invitations) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $modulePermissions
     */
    public function createAccount(array $data, string $role, int $institution, ?array $modulePermissions = null): User
    {

        $id = $this->invitations->create($data, $role, $institution, $modulePermissions);

        return User::findOrFail($id);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function send(User $recipient, string $notice): array
    {

        $status = $this->invitations->send($recipient->id);
        $message = match ($status) {
            InvitationStatus::Active => abort(409),
            InvitationStatus::Unconfigured => 'La cuenta está pendiente de activación. Configura Resend para enviar la invitación.',
            InvitationStatus::Throttled => 'Espera un minuto desde el último envío de esta invitación.',
            InvitationStatus::Failed => 'La cuenta sigue pendiente. Puedes reenviar la invitación desde tu panel.',
            InvitationStatus::Sent => $notice,
        };

        return ['ok' => $status === InvitationStatus::Sent, 'message' => $message];
    }
}
