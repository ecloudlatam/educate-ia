<?php

namespace App\Oral\Domain;

final class ExamRules
{
    public const ANSWER_SECONDS = 60;

    public static function accessible(object $attempt, bool $verified, bool $validLink, string $binding): bool
    {
        if ($attempt->practice_link_id && (! $attempt->participant || ! $attempt->browser_binding || ! $validLink)) {
            return false;
        }
        if ($attempt->browser_binding && ! hash_equals($attempt->browser_binding, hash('sha256', $binding))) {
            return false;
        }

        return ! $verified || $attempt->verified_at || $attempt->practice_link_id;
    }

    public static function alreadyClosed(array $state, int $position): bool
    {
        return $state['finished'] || $state['position'] > $position;
    }
}
