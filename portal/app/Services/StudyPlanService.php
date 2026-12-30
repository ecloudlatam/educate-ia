<?php

namespace App\Services;

use App\Models\StudyPlan;
use App\Models\User;
use App\Study\Application\PlanConversation;
use App\Study\Application\Ports\PlanStore;
use Illuminate\Support\Str;

final readonly class StudyPlanService
{
    public const METHODOLOGIES = PlanConversation::METHODOLOGIES;

    public function __construct(private PlanConversation $conversation, private PlanStore $store) {}

    public function createPlan(User $user, int $materialId, string $methodology = 'erca', ?string $title = null): StudyPlan
    {
        $id = $this->conversation->createPlan((object) $user->only(['id', 'institution_id']), $materialId, $methodology, $title, 'study-plan-'.Str::uuid());

        return StudyPlan::with(['messages', 'material'])->findOrFail($id);
    }

    public function sendMessage(StudyPlan $plan, User $user, string $userMessage, array $images = []): StudyPlan
    {
        abort_unless((int) $plan->institution_id === (int) $user->institution_id
            && ($user->role !== 'teacher' || (int) $plan->user_id === (int) $user->id), 403);
        $this->conversation->sendMessage((object) $plan->attributesToArray(), (object) $user->only(['id', 'institution_id']), $userMessage, $images);

        return $plan->fresh(['messages', 'material']);
    }

    public function loadSections(int $materialId): array
    {
        return $this->store->loadSections($materialId);
    }
}
