<?php

namespace App\Teaching\Infrastructure;

use App\Models\Attempt;
use App\Models\Institution;
use App\Models\User;
use App\Services\ModulePermissions;
use App\Services\Practices;
use App\Teaching\Application\Ports\BrowseWorkspaceStore;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class LaravelBrowseWorkspace implements BrowseWorkspaceStore
{
    public function attemptsBaseQuery(): object
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user || $user->role === 'superuser' || ! $user->can('attempts.review') || ! $user->can(ModulePermissions::EVALUATIONS)) {
            return Attempt::query()->whereRaw('1 = 0');
        }

        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';

        return Attempt::query()
            ->join('exams', 'attempts.exam_id', '=', 'exams.id')
            ->leftJoin('groups', 'groups.id', '=', 'exams.group_id')
            ->leftJoin('students', 'attempts.student_id', '=', 'students.id')
            ->tap(fn (Builder $query) => Practices::applyScope($query, $user, 'exams'))
            ->select([
                'attempts.*',
                'exams.title as exam_title',
                'exams.syllabus as exam_syllabus',
                'groups.name as group_name',
                DB::raw('coalesce(attempts.participant, students.name) as display_name'),
                DB::raw("{$dateExpr} as effective_at"),
                DB::raw('(select count(*) from oral_calls where oral_calls.attempt_id = attempts.id) as calls_count'),
                DB::raw('(select count(*) from answers where answers.attempt_id = attempts.id) as answers_count'),
                DB::raw('(select count(*) from camera_warnings where camera_warnings.attempt_id = attempts.id) as warnings_count'),
            ]);
    }

    public function availableMonths(): array
    {
        $tz = 'America/Guayaquil';
        $monthsEs = [
            '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
            '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
            '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre',
        ];

        $timestamps = $this->attemptsBaseQuery()
            ->reorder()
            ->pluck('effective_at')
            ->filter()
            ->all();

        $keys = collect($timestamps)
            ->map(fn ($ts) => now()->setTimestamp((int) $ts)->timezone($tz)->format('Y-m'))
            ->push(now()->timezone($tz)->format('Y-m'))
            ->unique()
            ->sortDesc()
            ->values();

        $options = [];
        foreach ($keys as $ym) {
            [$yr, $mo] = explode('-', $ym);
            $options[$ym] = ($monthsEs[$mo] ?? $mo).' '.$yr;
        }

        return $options;
    }

    public function availableCedulas(): array
    {
        return $this->attemptsBaseQuery()
            ->reorder()
            ->whereNotNull('attempts.participant_id')
            ->where('attempts.participant_id', '!=', '')
            ->distinct()
            ->orderBy('attempts.participant_id')
            ->pluck('attempts.participant_id', 'attempts.participant_id')
            ->all();
    }

    public function availableExams(): array
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user || $user->role === 'superuser' || ! $user->can('attempts.review')) {
            return [];
        }

        return Practices::applyScope(DB::table('exams'), $user, 'exams')
            ->orderBy('title')
            ->pluck('title', 'id')
            ->all();
    }

    public function availableGroups(): array
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user || $user->role === 'superuser') {
            return [];
        }

        return (new Practices($user))->groupOptions();
    }

    public function institutionGroupOptions(): array
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user || ! $user->institution_id) {
            return [];
        }

        return DB::table('groups')
            ->where('institution_id', $user->institution_id)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function institution(int $id): ?object
    {
        return DB::table('institutions')->find($id);
    }

    public function institutions(): object
    {
        return Institution::query()
            ->leftJoin('users', function ($join) {
                $join->on('users.institution_id', '=', 'institutions.id')->where('users.role', 'representative');
            })
            ->select([
                'institutions.*',
                'users.name as representative_name',
                'users.email as representative_email',
                'users.id as representative_id',
                'users.pending_activation',
            ]);

    }

    public function teachers(): object
    {
        return User::query()->where('institution_id', auth()->user()->institution_id)->where('role', 'teacher');
    }

    public function pendingRepresentative(int $id): object
    {
        return User::query()->where('role', 'representative')->where('pending_activation', true)->findOrFail($id);
    }

    public function memberships(int $id): array
    {
        return $this->teachers()->findOrFail($id)->groups()->orderBy('groups.name')->pluck('groups.name', 'groups.id')->all();
    }

    private function library(): Practices
    {
        return new Practices(auth()->user());
    }

    public function templates(): array
    {
        return $this->library()->virtualQuestionnaires()->pluck('title', 'id')->all();
    }

    public function template(int $id): ?object
    {
        return $this->library()->virtualQuestionnaires()->where('id', $id)->first();
    }

    public function rubrics(): array
    {
        return $this->library()->materials('rubric')->pluck('title', 'id')->all();
    }

    public function rubric(int $id): string
    {
        return $this->library()->materials('rubric')->where('id', $id)->firstOrFail()->body;
    }

    public function filterAttemptStatus(object $query, array $data): object
    {
        return match ($data['value'] ?? null) {
            'suspended' => $query->whereNotNull('attempts.suspended_at'),
            'finished' => $query->whereNotNull('attempts.finished_at')->whereNull('attempts.suspended_at'),
            'pending' => $query->whereNull('attempts.finished_at')->whereNull('attempts.suspended_at'),
            default => $query,
        };
    }

    public function filterExam(object $query, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $query->where('attempts.exam_id', (int) $data['value'])
                                : $query;
    }

    public function filterMonth(object $query, array $data): object
    {
        $tz = 'America/Guayaquil';
        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';
        $month = $data['value'] ?? null;
        if (! filled($month) || ! preg_match('/^\d{4}-\d{2}$/', $month)) {
            return $query;
        }
        $start = Carbon::createFromFormat('Y-m', $month, $tz)->startOfMonth()->timestamp;
        $end = Carbon::createFromFormat('Y-m', $month, $tz)->endOfMonth()->timestamp;

        return $query->whereRaw("{$dateExpr} between ? and ?", [$start, $end]);
    }

    public function filterParticipant(object $query, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $query->where('attempts.participant_id', $data['value'])
                                : $query;
    }

    public function filterGroup(object $query, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $query->where('exams.group_id', (int) $data['value'])
                                : $query;
    }

    public function searchExam(object $query, string $search): object
    {
        return $query
            ->orWhereRaw('lower(exams.title) like ?', ['%'.mb_strtolower($search).'%'])
            ->orWhereRaw('lower(coalesce(exams.syllabus, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchParticipant(object $query, string $search): object
    {
        return $query->orWhereRaw('lower(coalesce(attempts.participant, students.name, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchIdentification(object $query, string $search): object
    {
        return $query->orWhereRaw('lower(coalesce(attempts.participant_id, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function sortAttemptDate(object $query, string $direction): object
    {
        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';

        return $query->orderByRaw($dateExpr.(strtolower($direction) === 'desc' ? ' desc' : ' asc'));
    }

    public function filterTeacherStatus(object $query, array $data): object
    {
        return match ($data['value'] ?? null) {
            'active' => $query->where('pending_activation', false),
            'pending' => $query->where('pending_activation', true),
            default => $query,
        };
    }

    public function filterMembership(object $query, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $query->whereHas('groups', fn (Builder $g) => $g->where('groups.id', (int) $data['value']))
                                : $query;
    }

    public function searchEmail(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(users.email) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchTeacher(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(users.name) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function filterActivation(object $query, array $data): object
    {
        return match ($data['value'] ?? null) {
            'active' => $query->whereNotNull('users.id')->where('users.pending_activation', false),
            'pending' => $query->where('users.pending_activation', true),
            default => $query,
        };
    }

    public function searchContact(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(coalesce(users.email, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchRepresentative(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(coalesce(users.name, \'\')) like ?', ['%'.mb_strtolower($search).'%']);
    }

    public function searchInstitution(object $q, string $search): object
    {
        return $q->orWhereRaw('lower(institutions.name) like ?', ['%'.mb_strtolower($search).'%']);
    }
}
