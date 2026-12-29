<?php

namespace App\Teaching\Application;

use App\Oral\Application\SyncResults;
use App\Teaching\Domain\Assessment;

final readonly class ReviewTeaching
{
    public function __construct(private Ports\TeachingStore $store, private SyncResults $sync) {}

    public function attempt(object $user, int $id): ?object
    {
        return $this->store->attempt($user, $id);
    }

    public function syncTranscript(object $user, int $id): ?bool
    {
        $attempt = $this->attempt($user, $id);
        if (! $attempt) {
            return null;
        }
        if (! Assessment::completed($attempt)) {
            throw new \DomainException('Evaluación pendiente.');
        }

        return $this->sync->execute($id);
    }
}
