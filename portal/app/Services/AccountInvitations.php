<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Resend\Client;

class AccountInvitations
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $modulePermissions
     */
    public function createAccount(array $data, string $role, int $institution, ?array $modulePermissions = null): User
    {
        return DB::transaction(function () use ($data, $role, $institution, $modulePermissions): User {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'],
                'email' => Str::lower(trim($data['email'])),
                'password' => $data['password'] ?? Str::random(48),
                'teacher_group' => $data['teacher_group'] ?? null,
                'role' => $role,
                'institution_id' => $institution,
                'pending_activation' => $data['pending_activation'] ?? true,
            ])->save();
            $user->assignRole($role);
            if ($role === 'teacher') {
                ModulePermissions::syncForAcademic(
                    $user,
                    $modulePermissions ?? ModulePermissions::defaultsForAcademic()
                );
            }

            return $user;
        });
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function send(User $recipient, string $notice): array
    {
        if (! config('services.resend.key') || ! config('services.resend.from')) {
            return ['ok' => false, 'message' => 'La cuenta está pendiente de activación. Configura Resend para enviar la invitación.'];
        }

        $token = DB::transaction(function () use ($recipient): ?string {
            $locked = User::query()->lockForUpdate()->findOrFail($recipient->id);
            abort_unless($locked->pending_activation, 409);

            $broker = PasswordBroker::broker();
            if ($broker->getRepository()->recentlyCreatedToken($locked)) {
                return null;
            }

            return $broker->createToken($locked);
        });

        if ($token === null) {
            return ['ok' => false, 'message' => 'Espera un minuto desde el último envío de esta invitación.'];
        }

        $url = route('filament.'.$recipient->role.'.invitation', [$recipient, $token]);
        try {
            app(Client::class)->emails->send([
                'from' => config('services.resend.from'),
                'to' => [$recipient->email],
                'subject' => 'Activa tu cuenta de '.($recipient->role === 'teacher' ? 'académico' : 'representante').' en Educa IA',
                'text' => "Hola {$recipient->name}, usa este enlace para definir tu contraseña. El enlace vence en 24 horas.\n\n".$url,
            ]);
        } catch (\Throwable $exception) {
            logger()->warning('Resend no pudo enviar la invitación de activación.', ['error' => $exception::class]);

            return ['ok' => false, 'message' => 'La cuenta sigue pendiente. Puedes reenviar la invitación desde tu panel.'];
        }

        return ['ok' => true, 'message' => $notice];
    }
}
