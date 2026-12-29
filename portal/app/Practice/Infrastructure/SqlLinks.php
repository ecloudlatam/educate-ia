<?php

namespace App\Practice\Infrastructure;

use App\Practice\Application\Ports\LinkStore;
use Illuminate\Support\Facades\DB;

final class SqlLinks implements LinkStore
{
    public function byHash(string $hash): ?object
    {
        return DB::table('practice_links')->where('token_hash', $hash)->first();
    }
}
