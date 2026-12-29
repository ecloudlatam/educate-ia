<?php

namespace App\Proctoring\Application;

final readonly class ReportInfraction
{
    private const DUPLICATE_SECONDS = 6;

    public function __construct(private TrackIncidents $tracker) {}

    public function execute(\stdClass $attempt, string $kind, array $previous, int $now): array
    {
        if (isset($previous['at']) && $now - $previous['at'] <= self::DUPLICATE_SECONDS) {
            return ['warning' => $previous['kind'] ?? $kind, 'recorded' => false, ...$this->tracker->summary($attempt)];
        }

        return ['warning' => $kind, 'recorded' => true, ...$this->tracker->record($attempt, $kind, $now)];
    }
}
