<?php

namespace App\Invitations\Infrastructure;

use App\Invitations\Application\Ports\AccountStore;
use App\Invitations\Domain\AccountPolicy;
use App\Invitations\Domain\Invitation;
use App\Invitations\Domain\InvitationStatus;
use App\Models\User;
use App\Services\ModulePermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;

final class EloquentAccountStore implements AccountStore
{
    public function create(array $attributes, ?array $permissions): int
    {
        return DB::transaction(function () use ($attributes, $permissions): int {
            $attributes['password'] ??= Str::random(48);
            $user = User::forceCreate($attributes);
            $user->assignRole($attributes['role']);
            if ($attributes['role'] === 'teacher') {
                ModulePermissions::syncForAcademic($user, $permissions ?? ModulePermissions::defaultsForAcademic());
            }

            return $user->id;
        });
    }

    public function issue(int $id): Invitation|InvitationStatus
    {
        return DB::transaction(function () use ($id) {
            $user = User::query()->lockForUpdate()->findOrFail($id);
            $broker = PasswordBroker::broker();
            $pending = (bool) $user->pending_activation;
            $blocked = AccountPolicy::blocked($pending, $pending && $broker->getRepository()->recentlyCreatedToken($user));
            if ($blocked !== null) {
                return $blocked;
            }

            return new Invitation($id, $user->email, $user->name, $user->role, $broker->createToken($user));
        });
    }
}
