<?php

namespace App\Proctoring\Infrastructure;

use App\Proctoring\Application\Ports\IncidentStore;
use App\Proctoring\Domain\StrikePolicy;
use Illuminate\Support\Facades\DB;

final class SqlIncidentStore implements IncidentStore
{
    public function suspended(int $practiceLinkId, string $participantId): bool
    {
        return DB::table('attempts')
            ->where('practice_link_id', $practiceLinkId)
            ->where('participant_id', $participantId)
            ->whereNotNull('suspended_at')
            ->exists();
    }

    public function count(int $id): int
    {
        return DB::table('camera_warnings')->where('attempt_id', $id)->count();
    }

    public function link(int $id): ?object
    {
        return DB::table('practice_links')->find($id, ['expires_at']);
    }

    public function record(int $id, string $kind, int $now, StrikePolicy $policy): array
    {
        return DB::transaction(function () use ($id, $kind, $now, $policy) {
            $locked = DB::table('attempts')->where('id', $id)->lockForUpdate()->firstOrFail();
            $count = $this->count($id) + 1;
            DB::table('camera_warnings')->insert([
                'attempt_id' => $id,
                'kind' => $kind,
                'strike' => $count,
                'observed_at' => $now,
            ]);

            $decision = $policy->decide($count, (bool) $locked->suspended_at, $locked->suspension_reason, $kind);
            if ($decision['suspended'] && ! $locked->suspended_at) {
                DB::table('attempts')->where('id', $id)->update([
                    'suspended_at' => $now,
                    'suspension_reason' => $decision['suspensionReason'],
                    'finished_at' => $locked->finished_at ?? $now,
                ]);
                DB::table('answers')
                    ->where('attempt_id', $id)
                    ->whereNull('closed_at')
                    ->update(['closed_at' => $now, 'closed_by' => 'suspended']);
            }

            return $decision;
        }, 3);
    }
}
