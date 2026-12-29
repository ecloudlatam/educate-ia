<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Workspace;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
}
