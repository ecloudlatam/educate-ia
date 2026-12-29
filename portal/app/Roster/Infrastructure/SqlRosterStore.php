<?php

namespace App\Roster\Infrastructure;

use App\Roster\Application\Ports\RosterStore;
use Illuminate\Support\Facades\DB;

final class SqlRosterStore implements RosterStore
{
    public function sync(int $groupId, array $entries): array
    {
        return DB::transaction(function () use ($groupId, $entries): array {
            DB::table('student_groups')->where('id', $groupId)->lockForUpdate()->firstOrFail();
            $inserted = $updated = 0;
            foreach ($entries as $entry) {
                $member = DB::table('student_group_members')->where('student_group_id', $groupId)
                    ->where('identification', $entry['identification']);
                $attributes = array_filter($entry, fn ($value) => $value !== null);
                $attributes['updated_at'] = now();
                if ($member->exists()) {
                    $member->update($attributes);
                    $updated++;
                } else {
                    DB::table('student_group_members')->insert($attributes + ['student_group_id' => $groupId, 'created_at' => now()]);
                    $inserted++;
                }
            }

            return ['inserted' => $inserted, 'updated' => $updated, 'total' => $inserted + $updated];
        });
    }
}
