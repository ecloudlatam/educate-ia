<?php

namespace App\Practice\Infrastructure;

use App\Models\StudentGroup;
use App\Models\User;
use App\Practice\Application\Ports\ManageStudentGroupsStore;
use App\Services\Practices;
use App\Services\StudentRosterImporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class LaravelManageStudentGroups implements ManageStudentGroupsStore
{
    public function table(): object
    {
        /** @var User $user */
        $user = auth()->user();

        $query = StudentGroup::query()
            ->leftJoin('groups', 'groups.id', '=', 'student_groups.group_id')
            ->join('users', 'users.id', '=', 'student_groups.user_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'student_groups'))
            ->select([
                'student_groups.*',
                'groups.name as team_group_name',
                'users.name as author_name',
                DB::raw('(select count(*) from student_group_members where student_group_members.student_group_id = student_groups.id) as members_count'),
            ]);

        return $query;
    }

    public function canAccess(int $id): bool
    {
        return $this->table()->where('student_groups.id', $id)->exists();
    }

    public function members(int $id): object
    {
        abort_unless($this->canAccess($id), 403);

        return DB::table('student_group_members')
            ->where('student_group_id', $id)
            ->orderBy('identification')
            ->get();

    }

    public function remove(int $id): void
    {
        $this->table()->where('student_groups.id', $id)->firstOrFail()->delete();
    }

    public function create(array $data): void
    {
        DB::transaction(function () use ($data) {
            $practices = new Practices(auth()->user());
            $group = StudentGroup::query()->create([
                'institution_id' => auth()->user()->institution_id,
                'group_id' => $practices->resolveGroupId(null),
                'user_id' => auth()->id(),
                'name' => trim($data['name']),
                'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
            ]);

            if (filled($data['initial_list'] ?? null)) {
                $importer = app(StudentRosterImporter::class);
                $entries = $importer->parseText((string) $data['initial_list']);
                if ($entries !== []) {
                    $importer->syncEntries($group, $entries);
                }
            }
        });
    }

    public function searchGroup(object $q, string $search): object
    {
        return $q
            ->orWhereRaw('lower(student_groups.name) like ?', ['%'.mb_strtolower($search).'%'])
            ->orWhereRaw('lower(coalesce(student_groups.description, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }
}
