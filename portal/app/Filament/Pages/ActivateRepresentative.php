<?php

namespace App\Filament\Pages;

use App\Access\Application\ActivateAccount;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Forms\Components\Component;
use Filament\Http\Responses\Auth\Contracts\PasswordResetResponse;
use Filament\Pages\Auth\PasswordReset\ResetPassword;
use Livewire\Attributes\Locked;

class ActivateRepresentative extends ResetPassword
{
    #[Locked]
    public int $representativeId;

    #[Locked]
    public string $role;

    public function mount(?string $email = null, ?string $token = null, ?string $user = null): void
    {
        $representative = app(ActivateAccount::class)->preview($user, $token);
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
        app(ActivateAccount::class)->execute($this->representativeId, $this->token, $password);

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
}
