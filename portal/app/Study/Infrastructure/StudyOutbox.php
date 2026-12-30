<?php

namespace App\Study\Infrastructure;

use App\Models\StudyPlan;
use App\Models\User;
use App\Services\ModulePermissions;
use App\Services\Practices;
use App\Study\Application\Ports\StudyDispatch;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StudyOutbox implements StudyDispatch
{
    public function enabled(): bool
    {
        return filled(config('exam.question_bus_url'));
    }

    public function start(object $user, object $source, string $title, array $payload): int
    {
        $plan = new StudyPlan(['user_id' => $user->id, 'institution_id' => $user->institution_id, 'material_id' => $payload['material_id'], 'title' => $title, 'methodology' => $payload['methodology'], 'thread_id' => $payload['thread_id'], 'group_id' => $source->group_id ?? null, 'stage' => 'preparing']);
        $this->stage($plan, $user->id, 'overview', $payload);

        return $plan->id;
    }

    public function queueTurn(object $plan, object $user, array $payload): void
    {
        DB::transaction(function () use ($plan, $user, $payload) {
            $current = StudyPlan::where('institution_id', $user->institution_id)->lockForUpdate()->findOrFail($plan->id);
            if ($current->command_id || $current->stage === 'preparing' || $current->version !== $plan->version || $current->total_tokens !== $plan->total_tokens || $current->messages()->count() !== count($payload['history'])) {
                throw new \RuntimeException('La conversación cambió o hay una respuesta pendiente. Actualiza el chat.');
            }
            $this->stage($current, $user->id, 'turn', $payload);
        });
    }

    public function stage(StudyPlan $plan, int $actor, string $operation, array $payload, int $tokens = 0): void
    {
        $this->authorize($plan, $actor);
        $payload['model_name'] = config('exam.gemini_model');
        $plan->forceFill(['command_id' => (string) Str::uuid(), 'command_started' => now(), 'command_sent' => null, 'agent_status' => 'pending', 'command_context' => Crypt::encrypt(compact('actor', 'operation', 'payload', 'tokens'))])->save();
    }

    public function authorize(StudyPlan $plan, int $actor): User
    {
        $user = User::where('institution_id', $plan->institution_id)->findOrFail($actor);
        abort_unless(in_array($user->role, ['teacher', 'representative'], true) && ($user->role !== 'teacher' || $actor === $plan->user_id)
        && $user->mayUseWorkspace($user->role) && $user->can('exams.manage') && $user->can(ModulePermissions::LIBRARY)
        && (new Practices($user))->materials('questions')->where('materials.id',$plan->material_id)->exists(), 403);

        return $user;
    }
}
