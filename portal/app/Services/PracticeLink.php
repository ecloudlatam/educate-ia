<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PracticeLink
{
    public static function active(string $token): object
    {
        $link = DB::table('practice_links')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($link, 404);
        abort_if($link->revoked_at || $link->expires_at <= now()->timestamp, 410, 'La convocatoria terminó.');

        return $link;
    }
}
