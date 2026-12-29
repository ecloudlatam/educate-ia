<?php

namespace App\Access\Infrastructure;

use App\Access\Application\Ports\ManageGroupsStore;
use App\Models\Group;
use App\Models\User;
use App\Services\AccountInvitations;
use App\Services\ModulePermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LaravelManageGroups implements ManageGroupsStore
{
    public function professionals(): array
    {
        $user = auth()->user();

        return User::query()
            ->where('institution_id', $user->institution_id)
            ->where('role', 'teacher')
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->mapWithKeys(fn (User $member) => [$member->id => $member->name.' · '.$member->email])
            ->all();
    }

    private function syncGroupMembers(Group $group, array $memberIds): void
    {
        $validIds = User::query()
            ->where('institution_id', $group->institution_id)
            ->where('role', 'teacher')
            ->whereIn('id', array_map('intval', $memberIds))
            ->pluck('id')
            ->all();

        $previousIds = $group->users()->pluck('users.id')->all();
        $group->users()->sync($validIds);

        $affectedIds = array_unique([...$previousIds, ...$validIds]);
        if ($affectedIds !== []) {
            $users = User::query()->whereIn('id', $affectedIds)->get();
            foreach ($users as $member) {
                $label = DB::table('group_user')
                    ->join('groups', 'groups.id', '=', 'group_user.group_id')
                    ->where('group_user.user_id', $member->id)
                    ->where('groups.institution_id', $member->institution_id)
                    ->orderBy('groups.name')
                    ->pluck('groups.name')
                    ->implode(', ');
                $member->forceFill(['teacher_group' => $label !== '' ? mb_substr($label, 0, 80) : null])->save();
            }
        }
    }

    public function table(): object
    {
        /** @var User $user */
        $user = auth()->user();

        $query = Group::query()
            ->where('groups.institution_id', $user->institution_id)
            ->select([
                'groups.*',
                DB::raw('(select count(*) from group_user where group_user.group_id = groups.id) as members_count'),
                DB::raw('(select count(*) from exams where exams.group_id = groups.id) as exams_count'),
                DB::raw('(select count(*) from attempts join exams on attempts.exam_id = exams.id where exams.group_id = groups.id) as attempts_count'),
            ]);

        if ($user->role === 'teacher') {
            $ids = $user->groupIds();
            if ($ids === []) {
                return $query->whereRaw('1 = 0');
            }
            $query->whereIn('groups.id', $ids);
        }

        return $query;
    }

    public function memberNames(int $id): array
    {
        return $this->table()->findOrFail($id)->users()->orderBy('users.name')->pluck('users.name', 'users.id')->all();
    }

    private function authorize(): void
    {
        $user = auth()->user();
        abort_unless($user->role === 'representative' && $user->can('teachers.manage'), 403);
    }

    public function save(?int $id, array $data): void
    {
        $this->authorize();
        DB::transaction(function () use ($id, $data) {
            $group = $id === null ? new Group : $this->table()->lockForUpdate()->findOrFail($id);
            $group->institution_id = auth()->user()->institution_id;
            $group->name = trim($data['name']);
            $group->description = filled($data['description'] ?? null) ? trim($data['description']) : null;
            $group->save();
            $this->syncGroupMembers($group, $data['members'] ?? []);
        });
    }

    public function remove(int $id): void
    {
        $this->authorize();
        DB::transaction(function () use ($id) {
            $group = $this->table()->lockForUpdate()->findOrFail($id);
            abort_if($group->is_general, 403);
            $this->syncGroupMembers($group, []);
            $group->delete();
        });
    }

    public function assign(int $teacherId, array $ids): void
    {
        $this->authorize();
        User::query()->where('institution_id', auth()->user()->institution_id)->where('role', 'teacher')->findOrFail($teacherId)->syncInstitutionGroups($ids);
    }

    public function invite(array $data, string $notice): array
    {
        $this->authorize();
        $invitations = app(AccountInvitations::class);
        $member = $invitations->createAccount([
            'name' => trim($data['name']),
            'email' => $data['email'],
            'password' => Str::random(48),
            'pending_activation' => true,
        ], 'teacher', (int) auth()->user()->institution_id, $data['modules'] ?? ModulePermissions::defaultsForAcademic());
        if (! empty($data['group_ids'])) {
            $member->syncInstitutionGroups($data['group_ids']);
        }

        return $invitations->send($member, $notice);
    }

    public function searchGroup(object $q, string $search): object
    {
        return $q
            ->orWhereRaw('lower(groups.name) like ?', ['%'.mb_strtolower($search).'%'])
            ->orWhereRaw('lower(coalesce(groups.description, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }
}
