<?php

namespace App\Services;

use App\Practice\Application\FindActiveLink;
use App\Practice\Domain\LinkStatus;

class PracticeLink
{
    public static function active(string $token): object
    {
        $result = app(FindActiveLink::class)->execute($token, now()->timestamp);
        abort_if($result === LinkStatus::Missing, 404);
        abort_if($result === LinkStatus::Ended, 410, 'La convocatoria terminó.');

        return $result;
    }
}
