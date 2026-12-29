<?php

namespace App\Practice\Infrastructure;

use App\Models\PracticeLink;
use App\Practice\Application\Ports\ManageLinksStore;
use App\Services\Practices;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class LaravelManageLinks implements ManageLinksStore
{
    public function table(): object
    {
        $user = auth()->user();

        return PracticeLink::query()
            ->join('exams', 'practice_links.exam_id', '=', 'exams.id')
            ->join('users', 'users.id', '=', 'practice_links.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'exams.group_id')
            ->leftJoin('student_groups', 'student_groups.id', '=', 'practice_links.student_group_id')
            ->tap(fn (Builder $q) => Practices::applyScope($q, $user, 'exams'))
            ->select([
                'practice_links.*',
                'exams.title as exam_title',
                'groups.name as group_name',
                'student_groups.name as student_group_name',
                'users.name as author_name',
                DB::raw('(select count(*) from attempts where attempts.practice_link_id = practice_links.id) as attempts_count'),
            ]);
    }

    public function revoke(int $id): void
    {
        $owned = $this->table()->where('practice_links.id', $id)->firstOrFail();
        DB::table('practice_links')->where('id', $owned->id)->update(['revoked_at' => now()->timestamp]);
    }

    public function filterStatus(object $query, array $data): object
    {
        $now = now()->timestamp;

        return match ($data['value'] ?? null) {
            'active' => $query->whereNull('practice_links.revoked_at')->where('practice_links.expires_at', '>', $now),
            'revoked' => $query->whereNotNull('practice_links.revoked_at'),
            'expired' => $query->whereNull('practice_links.revoked_at')->where('practice_links.expires_at', '<=', $now),
            default => $query,
        };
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

    public function searchTitle(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(exams.title) like ?', ['%'.mb_strtolower($search).'%']);
    }
}
