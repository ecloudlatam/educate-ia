<?php

namespace App\Teaching\Infrastructure;

use App\Models\Exam;
use App\Models\User;
use App\Services\Practices;
use App\Teaching\Application\Ports\ListExamsStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class LaravelListExams implements ListExamsStore
{
    public function table(): object
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user || ! $user->can('exams.manage')) {
            return Exam::query()->whereRaw('1 = 0');
        }

        return Exam::query()
            ->join('users', 'users.id', '=', 'exams.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'exams.group_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'exams'))
            ->select([
                'exams.*',
                'users.name as author_name',
                'groups.name as group_name',
                DB::raw('(select count(*) from attempts where attempts.exam_id = exams.id) as attempts_count'),
            ]);
    }

    public function filterGroup(object $query, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $query->where('exams.group_id', (int) $data['value'])
                                : $query;
    }

    public function searchAuthor(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(users.name) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchGroup(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(coalesce(groups.name, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchExam(object $q, string $search): object
    {
        return $q
            ->orWhereRaw('lower(exams.title) like ?', ['%'.mb_strtolower($search).'%'])
            ->orWhereRaw('lower(coalesce(exams.syllabus, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }
}
