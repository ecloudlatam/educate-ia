<?php

namespace App\Services;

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

    private function owned(string $table)
    {
        return DB::table($table)->where("$table.institution_id", $this->actor->institution_id)
            ->when($this->actor->role === 'teacher', fn ($q) => $q->where("$table.user_id", $this->actor->id));
    }

    public function materials(string $kind)
    {
        return $this->owned('materials')->where('kind', $kind);
    }

    public function exams()
    {
        return $this->owned('exams');
    }

    public function links()
    {
        return $this->exams()->join('practice_links', 'practice_links.exam_id', '=', 'exams.id')
            ->join('users', 'users.id', '=', 'practice_links.user_id')->select('practice_links.*', 'exams.title', 'users.name');
    }

    public function publish(int $id, int $hours): string
    {
        abort_unless($this->actor->can('exams.manage') && $hours >= 1 && $hours <= 8760, 403);
        abort_unless($this->exams()->find($id), 404);
        $token = Str::random(64);
        DB::table('practice_links')->insert(['user_id' => $this->actor->id, 'exam_id' => $id, 'created_at' => now()->timestamp,
            'expires_at' => now()->addHours($hours)->timestamp, 'token_hash' => hash('sha256', $token), 'secret' => Crypt::encryptString($token)]);

        return route('practice.show',$token);
    }
}
