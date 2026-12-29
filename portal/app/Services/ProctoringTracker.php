<?php

namespace App\Services;

use App\Proctoring\Application\TrackIncidents;
use stdClass;

final readonly class ProctoringTracker
{
    public const LABELS = TrackIncidents::LABELS;

    public function __construct(private TrackIncidents $tracker) {}

    public function maxStrikes(): int
    {
        return $this->tracker->maxStrikes();
    }

    public function attemptKey(int $attemptId): string
    {
        return $this->tracker->attemptKey($attemptId);
    }

    public function linkIdentityKey(int $practiceLinkId, string $participantId): string
    {
        return $this->tracker->linkIdentityKey($practiceLinkId, $participantId);
    }

    public function identityKey(string $participantId): string
    {
        return $this->tracker->identityKey($participantId);
    }

    public function registerEntry(stdClass $attempt, ?stdClass $link = null): void
    {
        $this->tracker->registerEntry($attempt, $link, now()->timestamp);
    }

    public function isSuspendedForLink(int $practiceLinkId, string $participantId): bool
    {
        return $this->tracker->isSuspendedForLink($practiceLinkId, $participantId);
    }

    public function record(stdClass $attempt, string $kind): array
    {
        return $this->tracker->record($attempt, $kind, now()->timestamp);
    }

    public function summary(stdClass $attempt): array
    {
        return $this->tracker->summary($attempt);
    }
}
