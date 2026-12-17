<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Workspace;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Resend\Client;

class AdministrationController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->mayUseWorkspace($user->role), 403);
        $panel = Filament::getPanel($user->role, isStrict: true);
        abort_unless($panel && $user->canAccessPanel($panel), 403);

        return new RedirectResponse(Workspace::getUrl(panel: $panel->getId()));
    }

    public function institution(Request $request): RedirectResponse
    {
        abort_unless($request->user()->mayUseWorkspace('superuser'), 403);
        $request->merge(['email' => Str::lower($request->string('email')->trim()->toString())]);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:255|unique:users,email',
            'institution' => 'required|string|max:255|unique:institutions,name',
            'password' => 'prohibited',
            'password_confirmation' => 'prohibited',
        ]);

        $representative = DB::transaction(function () use ($data): User {
            $institution = DB::table('institutions')->insertGetId(['name' => $data['institution']]);

            return $this->createAccount([
                ...$data, 'password' => Str::random(48), 'pending_activation' => true,
            ], 'representative', $institution);
        });

        return $this->sendInvitation($representative, 'Institución creada e invitación enviada.');
    }

    public function resend(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->mayUseWorkspace('superuser'), 403);
        abort_unless($user->role === 'representative' && $user->pending_activation, 404);

        return $this->sendInvitation($user, 'Invitación reenviada.');
    }

    private function sendInvitation(User $representative, string $notice): RedirectResponse
    {
        if (! config('services.resend.key') || ! config('services.resend.from')) {
            return back()->withErrors(['mail' => 'La cuenta está pendiente de activación. Configura Resend para enviar la invitación.']);
        }

        $token = DB::transaction(function () use ($representative): ?string {
            $locked = User::query()->lockForUpdate()->findOrFail($representative->id);
            abort_unless($locked->pending_activation, 409);

            $broker = PasswordBroker::broker();
            if ($broker->getRepository()->recentlyCreatedToken($locked)) {
                return null;
            }

            return $broker->createToken($locked);
        });

        if ($token === null) {
            return back()->withErrors(['mail' => 'Espera un minuto desde el último envío de esta invitación.']);
        }

        $url = route('filament.representative.invitation', [$representative, $token]);
        try {
            app(Client::class)->emails->send([
                'from' => config('services.resend.from'),
                'to' => [$representative->email],
                'subject' => 'Activa tu cuenta de representante en Educa IA',
                'text' => "Hola {$representative->name}, usa este enlace para definir tu contraseña. El enlace vence en 24 horas.\n\n".$url,
            ]);
        } catch (\Throwable $exception) {
            logger()->warning('Resend no pudo enviar la invitación del representante.', ['error' => $exception::class]);

            return back()->withErrors(['mail' => 'La cuenta sigue pendiente. Puedes reenviar la invitación desde Instituciones.']);
        }

        return back()->with('notice', $notice);
    }

    public function teacher(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->mayUseWorkspace('representative'), 403);
        $request->merge(['email' => Str::lower($request->string('email')->trim()->toString())]);
        $data = $request->validate($this->accountRules());
        $this->createAccount($data, 'teacher', (int) $user->institution_id);

        return back()->with('notice', 'Cuenta docente creada.');
    }

    private function accountRules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => ['required', 'confirmed', 'max:72', Password::min(12)],
        ];
    }

    private function createAccount(array $data, string $role, int $institution): User
    {
        return DB::transaction(function () use ($data, $role, $institution): User {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'],
                'role' => $role, 'institution_id' => $institution,
                'pending_activation' => $data['pending_activation'] ?? false,
            ])->save();
            $user->assignRole($role);

            return $user;
        });
    }
}
