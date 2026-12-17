<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;

class RepresentativeInvitationController extends Controller
{
    private function validateInvitation(User $user, string $token): void
    {
        abort_unless($user->role === 'representative' && $user->pending_activation
            && Password::tokenExists($user, $token), 410, 'El enlace venció o ya se utilizó. Solicita una nueva invitación.');
    }

    public function show(User $user, string $token): View
    {
        $this->validateInvitation($user, $token);

        return view('activate-representative', compact('user', 'token'));
    }

    public function activate(Request $request, User $user, string $token): RedirectResponse
    {
        $this->validateInvitation($user, $token);
        $data = $request->validate([
            'password' => ['required', 'string', 'confirmed', 'max:72', PasswordRule::min(12)],
        ]);

        DB::transaction(function () use ($user, $token, $data): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->validateInvitation($locked, $token);
            $locked->forceFill([
                'password' => $data['password'],
                'pending_activation' => false,
                'email_verified_at' => now(),
            ])->save();
            Password::deleteToken($locked);
        });

        $request->session()->flash('notice', 'Cuenta activada. Ya puedes iniciar sesión.');

        return new RedirectResponse(route('filament.superuser.auth.login'));
    }
}
