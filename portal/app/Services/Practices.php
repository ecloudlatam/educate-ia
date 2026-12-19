<?php

namespace App\Services;

use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Practices
{
    public function __construct(private User $actor)
    {
        abort_unless($actor->mayUseWorkspace('teacher') || $actor->mayUseWorkspace('representative'), 403);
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
        abort_unless($allowed->exists(), 403, 'No tienes permiso para operar en este grupo.');

        return $id;
    }

    public function materials(string $kind)
    {
        return $this->owned('materials')->where('kind', $kind);
    }

    public function virtualQuestionnaires()
    {
        return $this->materials('questions')->where('usage_mode', 'virtual_exam')
            ->whereNull('parse_job')->where('body', '!=', '')->where('expected', '!=', '');
    }

    public function callContent(int $id): array
    {
        $source = $this->virtualQuestionnaires()->where('id', $id)->first();
        abort_unless($source, 404);
        $questions = Questionnaire::validate($source->body);
        $answers = array_map('trim', preg_split('/\R/u', trim($source->expected)));
        $items = json_decode($source->details ?? '{}', true)['graph_items'] ?? [];
        if (count($questions) !== count($answers) || array_intersect(['', '-'], $answers)
            || collect($items)->contains(fn ($item) => ($item['type'] ?? null) !== 'open_ended')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'mountedActionsData.0.questions_template' => 'Genera un cuestionario virtual con una respuesta esperada por cada pregunta abierta.',
            ]);
        }

        return [
            'questions' => json_encode($questions, JSON_THROW_ON_ERROR),
            'expected' => implode("\n", $answers),
            'document' => mb_substr((string) $source->document, 0, 32000),
        ];
    }

    public function exams()
    {
        return $this->owned('exams');
    }

    public function links()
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

    public function publish(int $id, int $hours, ?int $studentGroupId = null): string
    {
        abort_unless($this->actor->can('exams.manage') && $this->actor->can(ModulePermissions::EVALUATIONS) && $hours >= 1 && $hours <= 8760, 403);
        abort_unless($this->exams()->where('exams.id', $id)->exists(), 404);

        $resolvedStudentGroupId = null;
        if ($studentGroupId !== null && $studentGroupId > 0) {
            abort_unless(
                self::applyScope(DB::table('student_groups'), $this->actor, 'student_groups')
                    ->where('student_groups.id', $studentGroupId)
                    ->exists(),
                403
            );
            $resolvedStudentGroupId = $studentGroupId;
        }

        $token = Str::random(64);
        DB::table('practice_links')->insert([
            'user_id' => $this->actor->id,
            'exam_id' => $id,
            'student_group_id' => $resolvedStudentGroupId,
            'created_at' => now()->timestamp,
            'expires_at' => now()->addHours($hours)->timestamp,
            'token_hash' => hash('sha256', $token),
            'secret' => Crypt::encryptString($token),
        ]);

        return route('practice.show', $token);
    }
}
