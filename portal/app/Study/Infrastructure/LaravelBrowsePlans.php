<?php

namespace App\Study\Infrastructure;

use App\Models\StudyPlan;
use App\Models\User;
use App\Services\Practices;
use App\Study\Application\Ports\BrowsePlansStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class LaravelBrowsePlans implements BrowsePlansStore
{
    public function documents(): array
    {
        /** @var User $user */
        $user = auth()->user();

        return (new Practices($user))
            ->materials('questions')
            ->whereNull('materials.parse_job')
            ->where(function ($q): void {
                $q->whereNull('materials.usage_mode')
                    ->orWhere('materials.usage_mode', 'source_document');
            })
            ->orderByDesc('materials.id')
            ->get(['materials.id', 'materials.title', 'materials.page_count'])
            ->mapWithKeys(fn ($doc): array => [
                $doc->id => $doc->title.($doc->page_count ? " ({$doc->page_count} págs.)" : ''),
            ])
            ->all();
    }

    public function table(): object
    {
        /** @var User $user */
        $user = auth()->user();

        return StudyPlan::query()
            ->join('materials', 'materials.id', '=', 'study_plans.material_id')
            ->join('users', 'users.id', '=', 'study_plans.user_id')
            ->where('study_plans.institution_id', $user->institution_id)
            ->when($user->role === 'teacher', fn (Builder $q) => $q->where('study_plans.user_id', $user->id))
            ->select([
                'study_plans.*',
                'materials.title as book_title',
                'materials.page_count as book_pages',
                'users.name as author_name',
                DB::raw('(select count(*) from study_plan_messages where study_plan_messages.study_plan_id = study_plans.id) as messages_count'),
            ]);
    }

    public function find(int $planId, bool $withContent = false): ?object
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        return StudyPlan::query()
            ->where('id', $planId)
            ->where('institution_id', $user->institution_id)
            ->when($user->role === 'teacher', fn (Builder $q) => $q->where('user_id', $user->id))
            ->when($withContent, fn ($q) => $q->with(['messages', 'material']))->first();
    }

    public function remove(int $id): void
    {
        $plan = $this->find($id);
        abort_unless($plan, 404);
        $plan->delete();
    }

    public function searchPlan(object $q, string $search): object
    {
        return $q
            ->orWhereRaw('lower(study_plans.title) like ?', ['%'.mb_strtolower($search).'%'])
            ->orWhereRaw('lower(materials.title) like ?', ['%'.mb_strtolower($search).'%']);
    }
}
