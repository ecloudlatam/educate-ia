<?php

namespace App\Access\Infrastructure;

use App\Access\Application\Ports\ActivationStore;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

final class LaravelActivationStore implements ActivationStore
{
    public function find(?string $id, bool $lock): object
    {
        return User::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
    }

    public function valid(object $account, string $token): bool
    {
        return Password::tokenExists($account, $token);
    }

    public function transaction(callable $work): void
    {
        DB::transaction($work);
    }

    public function complete(object $representative, #[\SensitiveParameter] string $password): void
    {
        $representative->forceFill([
            'password' => $password,
            'pending_activation' => false,
            'email_verified_at' => now(),
        ])->save();
        Password::deleteToken($representative);
    }
}
