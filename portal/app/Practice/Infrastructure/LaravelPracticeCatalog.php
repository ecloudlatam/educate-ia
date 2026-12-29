<?php

namespace App\Practice\Infrastructure;

use App\Models\Group;
use App\Models\User;
use App\Practice\Application\Ports\PracticeCatalog;
use App\Practice\Domain\GroupDenied;
use Illuminate\Support\Facades\DB;

final class LaravelPracticeCatalog implements PracticeCatalog
{
    public function __construct(private User $actor) {}

    public function template(int $id): ?object
    {
        return $this->virtualQuestionnaires()->where('id', $id)->first();
    }

    public static function applyScope(object $query, User $actor, string $table): object
    {
        $query->where("{$table}.institution_id", $actor->institution_id);
        if ($actor->role === 'teacher') {
            $groupIds = $actor->groupIds();
            $generalId = Group::generalIdForInstitution($actor->institution_id);
            if ($generalId !== null && ! in_array($generalId, $groupIds, true)) {
                $groupIds[] = $generalId;
            }
            $query->where(function ($scope) use ($table, $actor, $groupIds) {
                if ($groupIds !== []) {
                    $scope->whereIn("{$table}.group_id", $groupIds);
                }
                $scope->orWhere(function ($own) use ($table, $actor) {
                    $own->whereNull("{$table}.group_id")->where("{$table}.user_id", $actor->id);
                });
            });
        }

        return $query;
    }

    private function owned(string $table)
    {
        return self::applyScope(DB::table($table), $this->actor, $table);
    }

    public function groupOptions(): array
    {
        $query = DB::table('groups')
            ->where('institution_id', $this->actor->institution_id)
            ->orderByDesc('is_general')
            ->orderBy('name');

        if ($this->actor->role === 'teacher') {
            $ids = $this->actor->groupIds();
            $generalId = Group::generalIdForInstitution($this->actor->institution_id);
            if ($generalId !== null && ! in_array($generalId, $ids, true)) {
                $ids[] = $generalId;
            }
            if ($ids === []) {
                return [];
            }
            $query->whereIn('id', $ids);
        }

        return $query->pluck('name', 'id')->all();
    }

    public function resolveGroupId(mixed $groupId = null): ?int
    {
        $id = $groupId !== null && $groupId !== '' ? (int) $groupId : null;
        if ($id === null) {
            if ($this->actor->role === 'representative') {
                return $this->actor->institution_id
                    ? Group::ensureGeneralForInstitution((int) $this->actor->institution_id)
                    : null;
            }

            if ($this->actor->role === 'teacher') {
                $ids = $this->actor->groupIds();
                if ($ids === []) {
                    return null;
                }

                $preferred = DB::table('groups')
                    ->where('institution_id', $this->actor->institution_id)
                    ->whereIn('id', $ids)
                    ->orderBy('is_general')
                    ->orderBy('id')
                    ->value('id');

                return $preferred ? (int) $preferred : $ids[0];
            }

            return null;
        }

        $allowed = DB::table('groups')
            ->where('institution_id', $this->actor->institution_id)
            ->where('id', $id);
        if ($this->actor->role === 'teacher') {
            $allowed->whereIn('id', $this->actor->groupIds());
        }
        if (! $allowed->exists()) {
            throw new GroupDenied('No tienes permiso para operar en este grupo.');
        }

        return $id;
    }

    public function materials(string $kind): object
    {
        return $this->owned('materials')->where('kind', $kind);
    }

    public function virtualQuestionnaires(): object
    {
        return $this->materials('questions')->where('usage_mode', 'virtual_exam')
            ->whereNull('parse_job')->where('body', '!=', '')->where('expected', '!=', '');
    }

    public function exams(): object
    {
        return $this->owned('exams');
    }

    public function links(): object
    {
        return $this->exams()
            ->join('practice_links', 'practice_links.exam_id', '=', 'exams.id')
            ->join('users', 'users.id', '=', 'practice_links.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'exams.group_id')
            ->select('practice_links.*', 'exams.title', 'exams.group_id', 'groups.name as group_name', 'users.name');
    }

    public function studentGroupOptions(): array
    {
        return self::applyScope(DB::table('student_groups'), $this->actor, 'student_groups')
            ->orderBy('student_groups.name')
            ->pluck('student_groups.name', 'student_groups.id')
            ->all();
    }
}
