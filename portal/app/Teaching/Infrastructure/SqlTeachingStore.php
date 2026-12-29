<?php

namespace App\Teaching\Infrastructure;

use App\Services\Practices;
use App\Teaching\Application\Ports\TeachingStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class SqlTeachingStore implements TeachingStore
{
    public function exists(int $tenant, string $email): bool
    {
        return DB::table('students')->where('institution_id', $tenant)->where('email', $email)->exists();
    }

    public function register(int $tenant, array $data): void
    {
        $reference = $data['reference']->store('references/'.$tenant, 'local');
        if (! $reference) {
            throw new \RuntimeException('No se pudo almacenar la referencia.');
        }
        try {
            DB::table('students')->insert([
                'institution_id' => $tenant, 'name' => $data['name'], 'email' => $data['email'], 'reference' => $reference,
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($reference);

            throw $exception;
        }

    }

    public function createExam(array $values): void
    {
        DB::table('exams')->insert($values);
    }

    public function exam(object $user, int $exam): ?object
    {
        return Practices::applyScope(DB::table('exams'), $user, 'exams')->where('exams.id', $exam)->first();
    }

    public function student(int $tenant, int $id): ?object
    {
        return DB::table('students')->where('institution_id', $tenant)->find($id);
    }

    public function invite(int $exam, int $student, string $hash, int $created, int $expires): void
    {
        DB::table('attempts')->insert([
            'exam_id' => $exam, 'student_id' => $student, 'token_hash' => $hash,
            'created_at' => $created, 'expires_at' => $expires,
        ]);

    }

    public function attempt(object $user, int $attempt): ?object
    {
        $query = DB::table('attempts')
            ->join('exams', 'attempts.exam_id', '=', 'exams.id')
            ->join('institutions', 'exams.institution_id', '=', 'institutions.id')
            ->leftJoin('groups', 'exams.group_id', '=', 'groups.id')
            ->leftJoin('students', 'attempts.student_id', '=', 'students.id')
            ->where('attempts.id', $attempt);
        Practices::applyScope($query, $user, 'exams');

        return $query->first([
            'attempts.*',
            'exams.rubric',
            'exams.expected',
            'exams.questions',
            'exams.syllabus',
            'exams.title',
            'groups.name as group_name',
            'institutions.name as institution_name',
            'students.email as student_email',
            DB::raw('coalesce(attempts.participant,students.name) as name'),
        ]);

    }

    public function details(int $attempt): array
    {
        return [
            'calls' => DB::table('oral_calls')->where('attempt_id', $attempt)->orderBy('started_at')->pluck('started_at'),
            'answers' => DB::table('answers')->where('attempt_id', $attempt)->orderBy('position')->get(),
            'warnings' => DB::table('camera_warnings')->where('attempt_id', $attempt)->orderBy('observed_at')->get(),
        ];
    }

    public function grade(int $attempt, array $data): void
    {
        DB::table('attempts')->where('id', $attempt)->update($data);
    }
}
