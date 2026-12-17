<?php

namespace App\Filament\Pages;

use App\Models\User;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Forms\Components\Component;
use Filament\Http\Responses\Auth\Contracts\PasswordResetResponse;
use Filament\Pages\Auth\PasswordReset\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Livewire\Attributes\Locked;

class ActivateRepresentative extends ResetPassword
{
    #[Locked]
    public int $representativeId;

    #[Locked]
    public string $role;

    public function mount(?string $email = null, ?string $token = null, ?string $user = null): void
    {
        $representative = User::query()->findOrFail($user);
        $this->ensureInvitationIsValid($representative, $token);
        $this->role = $representative->role;
        $this->representativeId = $representative->id;
        $this->token = $token;
        $this->form->fill(['email' => $representative->email]);
    }

    public function resetPassword(): ?PasswordResetResponse
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $password = $this->form->getState()['password'];
        DB::transaction(function () use ($password): void {
            $representative = User::query()->lockForUpdate()->findOrFail($this->representativeId);
            $this->ensureInvitationIsValid($representative, $this->token);
            $representative->forceFill([
                'password' => $password,
                'pending_activation' => false,
                'email_verified_at' => now(),
            ])->save();
            Password::deleteToken($representative);
        });

        $this->redirectRoute('filament.superuser.auth.login');

        return null;
    }

    public function getHeading(): string
    {
        return 'Activa tu cuenta de '.($this->role === 'teacher' ? 'docente' : 'representante');
    }

    public function getTitle(): string
    {
        return $this->getHeading();
    }

    public function getResetPasswordFormAction(): Action
    {
        return parent::getResetPasswordFormAction()->label('Activar cuenta');
    }

    protected function getPasswordFormComponent(): Component
    {
        return parent::getPasswordFormComponent()
            ->maxLength(72)
            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && strlen($value) > 72) {
                    $fail('La contraseña supera el tamaño permitido.');
                }
            })
            ->autocomplete('new-password');
    }

    private function ensureInvitationIsValid(User $representative, ?string $token): void
    {
        abort_unless($token && in_array($representative->role, ['teacher', 'representative'], true) && $representative->pending_activation
            && Password::tokenExists($representative, $token), 410, 'El enlace venció o ya se utilizó. Solicita una nueva invitación.');
    }
}
