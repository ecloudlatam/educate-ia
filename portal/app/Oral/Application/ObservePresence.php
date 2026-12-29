<?php

namespace App\Oral\Application;

use App\Proctoring\Application\TrackIncidents;
use App\Proctoring\Domain\PresencePolicy;

final readonly class ObservePresence
{
    public function __construct(private Ports\VisionGateway $vision, private TrackIncidents $tracker) {}

    public function execute(\stdClass $attempt, string $frame, array $previous, int $now): array
    {
        $decision = PresencePolicy::evaluate($this->vision->presence($frame), $previous, $now);
        $summary = $decision['record'] ? $this->tracker->record($attempt, $decision['response']['warning'], $now) : $this->tracker->summary($attempt);

        return ['sample' => $decision['sample'], 'response' => [...$decision['response'], ...$summary]];
    }
}
