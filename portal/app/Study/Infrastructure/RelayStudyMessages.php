<?php

namespace App\Study\Infrastructure;

use App\Models\StudyPlan;
use App\Study\Application\PlanConversation;
use App\Study\Application\Ports\PlanStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class RelayStudyMessages
{
    public function __construct(private StudyStreams $streams, private StudyOutbox $outbox, private PlanConversation $conversation, private PlanStore $store) {}

    public function execute(): void
    {
        foreach (StudyPlan::where('command_started', '<', now()->subHour())->limit(50)->pluck('command_id') as $id) {
            $this->finish($id, null);
        }
        foreach ($this->streams->receive() as $key => $event) {
            $id = $event['id'] ?? '';
            if (Str::isUuid($id)) {
                $data = json_decode($event['payload'] ?? '', true);
                $this->finish($id, ($event['event'] ?? '') === 'study.completed' && is_array($data) ? $data : null);
            }
            $this->streams->acknowledge($key);
        }
        foreach (StudyPlan::whereNotNull('command_id')->whereNull('command_sent')->orderBy('command_started')->limit(20)->get() as $plan) {
            try {
                $context = Crypt::decrypt($plan->command_context);
                $this->outbox->authorize($plan, $context['actor']);
            } catch (QueryException $e) {
                throw $e;
            } catch (\Exception $e) {
                $this->finish($plan->command_id, null);

                continue;
            }
            $this->streams->publish($plan->command_id, ['operation' => $context['operation'], 'request' => $context['payload']], Carbon::parse($plan->command_started)->addHour()->timestamp);
            StudyPlan::where('command_id', $plan->command_id)->update(['command_sent' => now()]);
        }
    }

    private function finish(string $id, ?array $data): void
    {
        DB::transaction(function () use ($id, $data) {
            $plan = StudyPlan::where('command_id', $id)->lockForUpdate()->first();
            if (! $plan) {
                return;
            }
            $clear = ['command_id' => null, 'command_context' => null, 'command_started' => null, 'command_sent' => null, 'agent_status' => null];
            if ($data !== null) {
                try {
                    DB::transaction(function () use ($plan, $data, $clear) {
                        $ctx = Crypt::decrypt($plan->command_context);
                        $user = $this->outbox->authorize($plan, $ctx['actor']);
                        if (($data['thread_id'] ?? null) !== $plan->thread_id || (! filled($data['assistant_message'] ?? null) && ($data['action'] ?? '') !== 'fetch_scope')) {
                            throw new \RuntimeException('Respuesta del plan inválida.');
                        }
                        if ($ctx['operation'] === 'overview') {
                            $plan->forceFill(['stage' => 'awaiting_scope', 'book_summary' => $data['book_summary'] ?? '', 'total_tokens' => (int) ($data['total_tokens'] ?? 0)]);
                            $plan->messages()->create(['role' => 'assistant', 'content' => $data['assistant_message'], 'meta' => ['stage' => $plan->stage, 'tokens' => $plan->total_tokens, 'langsmith_run_id' => $data['langsmith_run_id'] ?? null], 'created_at' => now()]);
                            $this->store->recordConsumptionLogs($data['consumption_logs'] ?? [], $user, $plan->material_id, $plan->group_id);
                        } else {
                            $next = $this->conversation->applyTurn((object) $plan->attributesToArray(), $user, $ctx['payload'], $data, $ctx['tokens']);
                            if ($next) {
                                $this->outbox->stage($plan, $user->id, 'turn', ...$next);

                                return;
                            }
                        }
                        $plan->forceFill($clear)->save();
                    });

                    return;
                } catch (QueryException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            $clear['agent_status'] = 'failed';
            StudyPlan::where('command_id',$id)->update($clear);
        });
    }
}
