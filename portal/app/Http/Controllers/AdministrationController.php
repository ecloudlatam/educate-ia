<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Workspace;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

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
            ...$this->accountRules(),
            'institution' => 'required|string|max:255|unique:institutions,name',
        ]);

        DB::transaction(function () use ($data) {
            $institution = DB::table('institutions')->insertGetId(['name' => $data['institution']]);
            $this->createAccount($data, 'representative', $institution);
        });

        return back()->with('notice', 'Institución y cuenta del representante creadas.');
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

    private function createAccount(array $data, string $role, int $institution): void
    {
        DB::transaction(function () use ($data, $role, $institution) {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'],
                'role' => $role, 'institution_id' => $institution,
            ])->save();
            $user->assignRole($role);
        });
    }
}
