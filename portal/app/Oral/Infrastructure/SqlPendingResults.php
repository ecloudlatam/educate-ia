<?php

namespace App\Oral\Infrastructure;

use App\Oral\Application\Ports\PendingResults;
use Illuminate\Support\Facades\DB;

final class SqlPendingResults implements PendingResults
{
    public function attempts(): iterable
    {
        return DB::table('attempts')->whereNotNull('finished_at')
            ->where('finished_at', '>=', now()->subDay()->timestamp)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('answers')->whereColumn('answers.attempt_id', 'attempts.id')->whereNull('transcript'))
            ->orderByDesc('finished_at')->pluck('id');
    }
}
