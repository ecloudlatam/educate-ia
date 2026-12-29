<?php

namespace App\Practice\Domain;

enum LinkStatus
{
    case Missing;
    case Ended;

    public static function check(?object $link, int $now): ?self
    {
        if (! $link) {
            return self::Missing;
        }

        return $link->revoked_at || $link->expires_at <= $now ? self::Ended : null;
    }
}
