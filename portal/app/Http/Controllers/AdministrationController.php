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

        $url = route('filament.'.$representative->role.'.invitation', [$representative, $token]);
        try {
            app(Client::class)->emails->send([
                'from' => config('services.resend.from'),
                'to' => [$representative->email],
                'subject' => 'Activa tu cuenta de '.($representative->role === 'teacher' ? 'docente' : 'representante').' en Educa IA',
                'text' => "Hola {$representative->name}, usa este enlace para definir tu contraseña. El enlace vence en 24 horas.\n\n".$url,
            ]);
        } catch (\Throwable $exception) {
            logger()->warning('Resend no pudo enviar la invitación de activación.', ['error' => $exception::class]);

            return back()->withErrors(['mail' => 'La cuenta sigue pendiente. Puedes reenviar la invitación desde tu panel.']);
        }

        return back()->with('notice', $notice);
    }

    public function teacher(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->mayUseWorkspace('representative'), 403);
        $request->merge(['email' => Str::lower($request->string('email')->trim()->toString())]);

        $data = $request->validate([
            'name' => 'required|string|max:120', 'email' => 'required|email|max:255|unique:users,email',
            'teacher_group' => 'nullable|string|max:80', 'password' => 'prohibited', 'password_confirmation' => 'prohibited',
        ]);
        $teacher = $this->createAccount([...$data, 'password' => Str::random(48), 'pending_activation' => true], 'teacher', (int) $user->institution_id);

        return $this->sendInvitation($teacher, 'Invitación docente enviada.');
    }

    public function manageTeacher(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor->mayUseWorkspace('representative') && $actor->institution_id === $user->institution_id && $user->role === 'teacher', 403);
        if ($request->input('action') === 'resend') {
            abort_unless($user->pending_activation, 409);

            return $this->sendInvitation($user, 'Invitación reenviada.');
        }
        $user->forceFill($request->validate(['teacher_group' => 'present|nullable|string|max:80']))->save();

        return back()->with('notice', 'Grupo actualizado.');
    }

    private function createAccount(array $data, string $role, int $institution): User
    {
        return DB::transaction(function () use ($data, $role, $institution): User {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'],
                'teacher_group' => $data['teacher_group'] ?? null, 'role' => $role, 'institution_id' => $institution,
                'pending_activation' => $data['pending_activation'] ?? false,
            ])->save();
            $user->assignRole($role);

            return $user;
        });
    }
}
