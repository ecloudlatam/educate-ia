<?php

namespace App\Access\Application;

final readonly class ActivateAccount
{
    public function __construct(private Ports\ActivationStore $store) {}

    public function preview(?string $id, ?string $token): object
    {
        return $this->checked($id, $token, false);
    }

    private function checked(?string $id, ?string $token, bool $lock): object
    {
        $user = $this->store->find($id, $lock);
        abort_unless($token && in_array($user->role, ['teacher', 'representative'], true) && $user->pending_activation && $this->store->valid($user, $token), 410, 'El enlace venció o ya se utilizó. Solicita una nueva invitación.');

        return $user;
    }

    public function execute(int $id, ?string $token, #[\SensitiveParameter] string $password): void
    {
        $this->store->transaction(function () use ($id, $token, $password): void {
            $this->store->complete($this->checked((string) $id, $token, true), $password);
        });
    }
}
