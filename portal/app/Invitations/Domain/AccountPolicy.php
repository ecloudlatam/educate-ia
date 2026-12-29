<?php

namespace App\Invitations\Domain;

final class AccountPolicy
{
    public static function attributes(array $data, string $role, int $institution): array
    {
        return [
            'name' => $data['name'],
            'email' => mb_strtolower(trim($data['email'])),
            'password' => $data['password'] ?? null,
            'teacher_group' => $data['teacher_group'] ?? null,
            'role' => $role,
            'institution_id' => $institution,
            'pending_activation' => $data['pending_activation'] ?? true,
        ];
    }

    public static function blocked(bool $pending, bool $recent): ?InvitationStatus
    {
        return ! $pending ? InvitationStatus::Active : ($recent ? InvitationStatus::Throttled : null);
    }
}
