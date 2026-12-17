<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;

class RepresentativeInvitationController extends Controller
{
    public function show(User $user, string $token): RedirectResponse
    {
        return new RedirectResponse(route('filament.representative.invitation', [$user, $token]));
    }
}
