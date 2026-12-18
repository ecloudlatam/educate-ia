<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Workspace;
use App\Models\Group;
use App\Models\User;
use App\Services\AccountInvitations;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    public function institution(Request $request, AccountInvitations $invitations): RedirectResponse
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

        $representative = DB::transaction(function () use ($data, $invitations): User {
            $institution = DB::table('institutions')->insertGetId(['name' => $data['institution']]);
            $generalGroupId = Group::ensureGeneralForInstitution($institution);

            $rep = $invitations->createAccount([
                ...$data, 'password' => Str::random(48), 'pending_activation' => true,
            ], 'representative', $institution);
            $rep->syncInstitutionGroups([$generalGroupId]);

            return $rep;
        });

        return $this->respondInvitation($invitations->send($representative, 'Institución creada e invitación enviada.'));
    }

    public function resend(Request $request, User $user, AccountInvitations $invitations): RedirectResponse
    {
        abort_unless($request->user()->mayUseWorkspace('superuser'), 403);
        abort_unless($user->role === 'representative' && $user->pending_activation, 404);

        return $this->respondInvitation($invitations->send($user, 'Invitación reenviada.'));
    }

    public function teacher(Request $request, AccountInvitations $invitations): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->mayUseWorkspace('representative'), 403);
        $request->merge(['email' => Str::lower($request->string('email')->trim()->toString())]);

        $data = $request->validate([
            'name' => 'required|string|max:120', 'email' => 'required|email|max:255|unique:users,email',
            'teacher_group' => 'nullable|string|max:80', 'password' => 'prohibited', 'password_confirmation' => 'prohibited',
        ]);
        $teacher = $invitations->createAccount([...$data, 'password' => Str::random(48), 'pending_activation' => true], 'teacher', (int) $user->institution_id);
        $this->syncLegacyGroupName($teacher, $data['teacher_group'] ?? null);

        return $this->respondInvitation($invitations->send($teacher, 'Invitación docente enviada.'));
    }

    public function manageTeacher(Request $request, User $user, AccountInvitations $invitations): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor->mayUseWorkspace('representative') && $actor->institution_id === $user->institution_id && $user->role === 'teacher', 403);
        if ($request->input('action') === 'resend') {
            abort_unless($user->pending_activation, 409);

            return $this->respondInvitation($invitations->send($user, 'Invitación reenviada.'));
        }
        $validated = $request->validate(['teacher_group' => 'present|nullable|string|max:80']);
        $user->forceFill($validated)->save();
        $this->syncLegacyGroupName($user, $validated['teacher_group'] ?? null);

        return back()->with('notice', 'Grupo actualizado.');
    }

    private function syncLegacyGroupName(User $teacher, ?string $groupName): void
    {
        $name = trim((string) $groupName);
        if ($name === '') {
            $teacher->groups()->detach();

            return;
        }
        $groupId = DB::table('groups')
            ->where('institution_id', $teacher->institution_id)
            ->where('name', $name)
            ->value('id');
        if (! $groupId) {
            $groupId = DB::table('groups')->insertGetId([
                'institution_id' => $teacher->institution_id,
                'name' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $teacher->syncInstitutionGroups([$groupId]);
    }

    private function respondInvitation(array $result): RedirectResponse
    {
        return $result['ok']
            ? back()->with('notice', $result['message'])
            : back()->withErrors(['mail' => $result['message']]);
    }
}
