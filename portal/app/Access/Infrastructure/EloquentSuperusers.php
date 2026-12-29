<?php

namespace App\Access\Infrastructure;

use App\Access\Application\Ports\SuperuserAccounts;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class EloquentSuperusers implements SuperuserAccounts
{
    public function exists(string $email): bool
    {
        return User::query()->where('email', $email)->exists();
    }

    public function create(string $name, string $email, #[\SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($name, $email, $password) {
            $user = new User;
            $user->forceFill([
                'name' => $name, 'email' => $email, 'password' => $password, 'role' => 'superuser',
            ])->save();
            $user->assignRole('superuser');
        });
    }
}
