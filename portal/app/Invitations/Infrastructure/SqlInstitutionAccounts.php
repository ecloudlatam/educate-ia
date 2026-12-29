<?php

namespace App\Invitations\Infrastructure;

use App\Invitations\Application\Ports\InstitutionAccounts;
use App\Models\Group;
use App\Models\User;
use App\Services\AccountInvitations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SqlInstitutionAccounts implements InstitutionAccounts
{
    public function representative(array $data): User
    {
        $invitations = app(AccountInvitations::class);

        return DB::transaction(function () use ($data, $invitations): User {
            $institution = DB::table('institutions')->insertGetId(['name' => $data['institution']]);
            $generalGroupId = Group::ensureGeneralForInstitution($institution);

            $rep = $invitations->createAccount([
                ...$data, 'password' => Str::random(48), 'pending_activation' => true,
            ], 'representative', $institution);
            $rep->syncInstitutionGroups([$generalGroupId]);

            return $rep;
        });
    }
}
