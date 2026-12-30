<?php

namespace App\Questions\Infrastructure;

use App\Jobs\GenerateQuestions;
use App\Models\User;
use App\Questions\Application\Ports\GenerationQueue;
use App\Services\ModulePermissions;
use App\Services\Practices;
use Illuminate\Support\Facades\DB;

final class DatabaseGenerationQueue implements GenerationQueue
{
    public function enqueue(array $config): bool
    {
        $key = hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($key, $config) {
            $inserted = DB::table('question_generations')->insertOrIgnore([
                'active_key' => $key, 'status' => 'queued', 'title' => $config['title'],
                'user_id' => $config['user_id'], 'institution_id' => $config['institution_id'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $inserted) {
                return false;
            }
            $id = DB::table('question_generations')->where('active_key', $key)->value('id');
            // In the default database queue, persist the job and status atomically.
            if (config('queue.default') === 'database' && ! config('queue.connections.database.connection')) {
                GenerateQuestions::dispatch($id, $config)->beforeCommit();
            } else {
                DB::afterCommit(function () use ($id, $config) {
                    try {
                        GenerateQuestions::dispatch($id, $config);
                    } catch (\Throwable $error) {
                        $this->failed($id);
                        throw $error;
                    }
                });
            }

            return true;
        });
    }

    public function recent(int $institutionId, int $userId): ?object
    {
        return DB::table('question_generations')->where('institution_id', $institutionId)
            ->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNotNull('active_key')->orWhere('updated_at', '>=', now()->subHour()))
            ->orderByRaw('case when active_key is null then 1 else 0 end')
            ->orderByDesc('updated_at')->orderByDesc('id')->first(['title', 'status']);
    }

    public function claim(int $id, array $config): bool
    {
        $claimed = DB::table('question_generations')->where('id', $id)
            ->where('user_id', $config['user_id'])->where('institution_id', $config['institution_id'])
            ->where('status', 'queued')->update(['status' => 'running', 'updated_at' => now()]);
        if (! $claimed) {
            return false;
        }

        $this->authorize($config);

        return true;
    }

    public function authorize(array $config): void
    {
        $actor = User::query()->where('institution_id', $config['institution_id'])->findOrFail($config['user_id']);
        $library = new Practices($actor);
        abort_unless(in_array($actor->role, ['teacher', 'representative'], true) && $actor->mayUseWorkspace($actor->role)
            && $actor->can('exams.manage') && $actor->can(ModulePermissions::LIBRARY)
            && $library->materials('questions')->where('id', $config['source_material_id'])->exists()
            && $library->resolveGroupId($config['group_id']) === $config['group_id'], 403);
    }

    public function failed(int $id): void
    {
        DB::table('question_generations')->where('id', $id)->whereNotNull('active_key')
            ->update(['active_key' => null, 'status' => 'failed', 'updated_at' => now()]);
    }
}
