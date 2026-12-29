<?php

namespace App\Teaching\Infrastructure;

use App\Models\StudyPlan;
use App\Models\StudyPlanMessage;
use App\Services\Practices;
use App\Teaching\Application\Ports\ReportStore;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class SqlReportStore implements ReportStore
{
    public function report(object $user, array $filters): array
    {
        $tenant = $user->institution_id;
        $tz = 'America/Guayaquil';
        $cedula = trim((string) ($filters['cedula'] ?? ''));
        $month = $filters['month'] ?? null;
        $examId = isset($filters['exam_id']) && $filters['exam_id'] !== '' ? (int) $filters['exam_id'] : null;
        $groupId = isset($filters['group_id']) && $filters['group_id'] !== '' ? (int) $filters['group_id'] : null;
        $status = $filters['status'] ?? 'all';

        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';

        $query = DB::table('attempts')
            ->join('exams', 'attempts.exam_id', '=', 'exams.id')
            ->join('institutions', 'exams.institution_id', '=', 'institutions.id')
            ->leftJoin('groups', 'exams.group_id', '=', 'groups.id')
            ->leftJoin('students', 'attempts.student_id', '=', 'students.id');
        Practices::applyScope($query, $user, 'exams');

        if ($cedula !== '') {
            $query->where('attempts.participant_id', 'like', '%'.$cedula.'%');
        }
        if ($examId) {
            $query->where('attempts.exam_id', $examId);
        }
        if ($groupId) {
            $query->where('exams.group_id', $groupId);
        }
        if ($month) {
            $start = Carbon::createFromFormat('Y-m', $month, $tz)->startOfMonth()->timestamp;
            $end = Carbon::createFromFormat('Y-m', $month, $tz)->endOfMonth()->timestamp;
            $query->whereRaw("{$dateExpr} between ? and ?", [$start, $end]);
        }
        if ($status === 'suspended') {
            $query->whereNotNull('attempts.suspended_at');
        } elseif ($status === 'finished') {
            $query->whereNotNull('attempts.finished_at')->whereNull('attempts.suspended_at');
        } elseif ($status === 'pending') {
            $query->whereNull('attempts.finished_at')->whereNull('attempts.suspended_at');
        }

        $attempts = $query
            ->orderByDesc(DB::raw($dateExpr))
            ->orderByDesc('attempts.id')
            ->get([
                'attempts.*',
                'exams.title',
                'exams.syllabus',
                'groups.name as group_name',
                'institutions.name as institution_name',
                'students.email as student_email',
                DB::raw('coalesce(attempts.participant, students.name) as name'),
                DB::raw("{$dateExpr} as effective_at"),
            ]);

        $attemptIds = $attempts->pluck('id')->all();
        $warningsByAttempt = $attemptIds
            ? DB::table('camera_warnings')
                ->whereIn('attempt_id', $attemptIds)
                ->orderBy('observed_at')
                ->get()
                ->groupBy('attempt_id')
            : collect();

        $institution = DB::table('institutions')->find($tenant);
        $selectedExam = $examId
            ? Practices::applyScope(DB::table('exams'), $user, 'exams')->find($examId, ['id', 'title', 'syllabus'])
            : null;
        $selectedGroup = $groupId
            ? DB::table('groups')->where('institution_id', $tenant)->find($groupId, ['id', 'name'])
            : null;

        return compact('institution', 'attempts', 'warningsByAttempt', 'selectedExam', 'selectedGroup', 'cedula', 'month', 'status', 'tz');
    }

    public function printable(object $user, int $material): ?object
    {
        $query = DB::table('materials')
            ->join('institutions', 'materials.institution_id', '=', 'institutions.id')
            ->join('users', 'materials.user_id', '=', 'users.id')
            ->leftJoin('groups', 'materials.group_id', '=', 'groups.id')
            ->where('materials.id', $material)
            ->where('materials.kind', 'questions')
            ->where('materials.usage_mode', 'physical_exam');
        Practices::applyScope($query, $user, 'materials');

        return $query->first([
            'materials.*',
            'institutions.name as institution_name',
            'users.name as author_name',
            'groups.name as group_name',
        ]);

    }

    public function study(object $user, int $planId, int $messageId): ?array
    {
        $tenant = $user->institution_id;
        $studyPlan = StudyPlan::query()
            ->where('id', $planId)
            ->where('institution_id', $tenant)
            ->when($user->role === 'teacher', fn ($q) => $q->where('user_id', $user->id))
            ->first();
        if (! $studyPlan) {
            return null;
        }

        $msg = StudyPlanMessage::query()
            ->where('id', $messageId)
            ->where('study_plan_id', $studyPlan->id)
            ->first();
        $document = is_array($msg?->meta['document'] ?? null) ? $msg->meta['document'] : null;
        if ($document === null) {
            return null;
        }

        $institutionName = (string) (DB::table('institutions')->where('id', $tenant)->value('name') ?: 'Educa IA');

        return [$studyPlan, $document, $institutionName];
    }
}
