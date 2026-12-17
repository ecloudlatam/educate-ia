<?php

namespace App\Filament\Pages;

use App\Models\User;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Facades\Filament;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Pages\Auth\Login;
use Illuminate\Support\Str;

class PortalLogin extends Login
{
    public function mount(): void
    {
        if (Filament::auth()->check()) {
            $this->redirectRoute('dashboard');

            return;
        }

        $this->form->fill();
    }

    public function authenticate(): ?LoginResponse
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $data = $this->form->getState();
        $credentials = $this->getCredentialsFromFormData($data);
        $credentials['email'] = Str::lower(trim($credentials['email']));
        if (! Filament::auth()->attemptWhen(
            $credentials,
            fn (User $user): bool => $user->mayUseWorkspace($user->role),
            $data['remember'] ?? false,
        )) {
            $this->throwFailureValidationException();
        }

        session()->regenerate();
        $this->redirectRoute('dashboard');

        return null;
    }
}
