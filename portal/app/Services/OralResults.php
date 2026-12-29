<?php

namespace App\Services;

use App\Oral\Application\SyncResults;

final readonly class OralResults
{
    public function __construct(private SyncResults $results) {}

    public function sync(int $attempt): bool
    {
        return $this->results->execute($attempt);
    }
}
