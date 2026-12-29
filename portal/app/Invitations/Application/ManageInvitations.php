<?php

namespace App\Invitations\Application;

use App\Invitations\Application\Ports\AccountStore;
use App\Invitations\Application\Ports\InvitationSender;
use App\Invitations\Domain\AccountPolicy;
use App\Invitations\Domain\InvitationStatus;

final readonly class ManageInvitations
{
    public function __construct(private AccountStore $accounts, private InvitationSender $sender) {}

    public function create(array $data, string $role, int $institution, ?array $permissions): int
    {
        return $this->accounts->create(AccountPolicy::attributes($data, $role, $institution), $permissions);
    }

    public function send(int $id): InvitationStatus
    {
        if (! $this->sender->configured()) {
            return InvitationStatus::Unconfigured;
        }
        $invitation = $this->accounts->issue($id);
        if ($invitation instanceof InvitationStatus) {
            return $invitation;
        }

        return $this->sender->send($invitation) ? InvitationStatus::Sent : InvitationStatus::Failed;
    }
}
