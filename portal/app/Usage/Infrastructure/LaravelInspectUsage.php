<?php

namespace App\Usage\Infrastructure;

use App\Infrastructure\Http\CircuitBreaker;
use App\Models\ApiConsumption;
use App\Models\User;
use App\Services\Practices;
use App\Usage\Application\Ports\InspectUsageStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class LaravelInspectUsage implements InspectUsageStore
{
    public function scopedQuery(): object
    {
        /** @var User $user */
        $user = auth()->user();

        $query = ApiConsumption::query()
            ->leftJoin('users', 'users.id', '=', 'api_consumptions.user_id')
            ->leftJoin('groups', 'groups.id', '=', 'api_consumptions.group_id')
            ->leftJoin('materials', 'materials.id', '=', 'api_consumptions.material_id')
            ->select([
                'api_consumptions.*',
                'users.name as user_name',
                'groups.name as group_name',
                'materials.title as material_title',
            ]);

        if ($user->role === 'superuser') {
            return $query;
        }

        $query->where('api_consumptions.institution_id', $user->institution_id);

        if ($user->role === 'teacher') {
            $groupIds = $user->groupIds();
            $query->where(function (Builder $scope) use ($user, $groupIds): void {
                $scope->where('api_consumptions.user_id', $user->id);
                if ($groupIds !== []) {
                    $scope->orWhereIn('api_consumptions.group_id', $groupIds);
                }
            });
        }

        return $query;
    }

    public function getViewData(): array
    {
        $base = $this->scopedQuery()->reorder();

        $totals = (clone $base)->selectRaw(
            'count(*) as calls_count,
             coalesce(sum(api_consumptions.prompt_tokens), 0) as prompt_sum,
             coalesce(sum(api_consumptions.completion_tokens), 0) as completion_sum,
             coalesce(sum(api_consumptions.total_tokens), 0) as tokens_sum,
             coalesce(sum(api_consumptions.credits_used), 0) as credits_sum,
             coalesce(sum(api_consumptions.estimated_cost_usd), 0) as cost_sum'
        )->first();

        $perMember = (clone $base)
            ->select([
                DB::raw("coalesce(users.name, 'Sistema / Automático') as member_name"),
                DB::raw("coalesce(groups.name, 'Sin grupo') as member_group"),
                DB::raw('count(*) as calls_count'),
                DB::raw('coalesce(sum(api_consumptions.prompt_tokens), 0) as prompt_sum'),
                DB::raw('coalesce(sum(api_consumptions.completion_tokens), 0) as completion_sum'),
                DB::raw('coalesce(sum(api_consumptions.total_tokens), 0) as tokens_sum'),
                DB::raw('coalesce(sum(api_consumptions.credits_used), 0) as credits_sum'),
                DB::raw('coalesce(sum(api_consumptions.estimated_cost_usd), 0) as cost_sum'),
            ])
            ->groupBy(
                DB::raw("coalesce(users.name, 'Sistema / Automático')"),
                DB::raw("coalesce(groups.name, 'Sin grupo')")
            )
            ->orderByDesc(DB::raw('coalesce(sum(api_consumptions.total_tokens), 0)'))
            ->limit(25)
            ->get();

        return [
            'totals' => $totals,
            'perMember' => $perMember,
        ];
    }

    public function groupFilterOptions(): array
    {
        /** @var User $user */
        $user = auth()->user();
        if ($user->role === 'superuser') {
            return DB::table('groups')->orderBy('name')->pluck('name', 'id')->all();
        }

        return (new Practices($user))->groupOptions();
    }

    public function userFilterOptions(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $query = DB::table('users')->orderBy('name');
        if ($user->role !== 'superuser') {
            $query->where('institution_id', $user->institution_id);
        }

        return $query->pluck('name', 'id')->all();
    }

    public function topology(string $mermaid): array
    {
        $project = 'educate-ia';
        $tracingActive = false;

        if (filled(config('exam.internal_token'))) {
            try {
                $res = app(CircuitBreaker::class)->execute('graph-topology', fn () => Http::baseUrl((string) config('exam.agents_url'))
                    ->withToken((string) config('exam.internal_token'))
                    ->acceptJson()
                    ->timeout(5)
                    ->get('/graph/topology'));
                if ($res->successful()) {
                    $mermaid = (string) ($res->json('mermaid') ?: $mermaid);
                    $project = (string) ($res->json('langsmith_project') ?: $project);
                    $tracingActive = (bool) $res->json('langsmith_tracing');
                }
            } catch (\Throwable) {
                // Fallback a la definición estática del grafo cuando agents no está corriendo localmente
            }
        }

        return compact('mermaid', 'project', 'tracingActive');
    }

    public function filterStatus(object $q, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $q->where('api_consumptions.status', $data['value'])
                                : $q;
    }

    public function filterProvider(object $q, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $q->where('api_consumptions.provider', $data['value'])
                                : $q;
    }

    public function filterUser(object $q, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $q->where('api_consumptions.user_id', (int) $data['value'])
                                : $q;
    }

    public function filterGroup(object $q, array $data): object
    {
        return filled($data['value'] ?? null)
                                ? $q->where('api_consumptions.group_id', (int) $data['value'])
                                : $q;
    }

    public function searchMaterial(object $q, string $search): object
    {
        return $q
            ->orWhereRaw('lower(api_consumptions.extracted_type) like ?', ['%'.mb_strtolower($search).'%'])
            ->orWhereRaw("lower(coalesce(materials.title, '')) like ?", ['%'.mb_strtolower($search).'%']);
    }

    public function searchUser(object $q, string $search): object
    {
        return $q->orWhereRaw("lower(coalesce(users.name, '')) like ?", ['%'.mb_strtolower($search).'%']);
    }
}
