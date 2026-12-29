<?php

namespace App\Teaching\Domain;

final class Assessment
{
    public const INVITATION_SECONDS = 48 * 3600;

    public static function completed(object $attempt): bool
    {
        return (bool) $attempt->finished_at;
    }
}
