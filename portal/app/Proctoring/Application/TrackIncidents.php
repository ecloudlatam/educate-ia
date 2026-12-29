<?php

namespace App\Proctoring\Application;

use App\Proctoring\Application\Ports\IncidentCache;
use App\Proctoring\Application\Ports\IncidentStore;
use App\Proctoring\Domain\StrikePolicy;
use stdClass;

final readonly class TrackIncidents
{
    public function __construct(private IncidentStore $store, private IncidentCache $cache, private StrikePolicy $policy) {}

    public const LABELS = [
        'out_of_frame' => 'Fuera de encuadre',
        'movement' => 'Cambio de posición o alejamiento',
        'multiple_people' => 'Más de una persona en cámara',
        'camera_off' => 'Cámara interrumpida',
        'cell_phone' => 'Teléfono detectado en cámara',
        'book' => 'Libro o apuntes detectados en cámara',
        'laptop' => 'Dispositivo adicional detectado en cámara',
        'cap' => 'Gorra o sombrero detectado en cámara',
        'sunglasses' => 'Gafas oscuras detectadas en cámara',
        'headphones' => 'Auriculares detectados en cámara',
        'tab_switch' => 'Cambio de pestaña durante la evaluación',
        'window_blur' => 'Salida de ventana durante la evaluación',
    ];

    public function maxStrikes(): int
    {
        return $this->policy->limit;
    }

    private function localTime(int $now): string
    {
        return (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('America/Guayaquil'))->format(DATE_ATOM);
    }

    public function attemptKey(int $attemptId): string
    {
        return "proctoring:attempt:{$attemptId}";
    }

    public function linkIdentityKey(int $practiceLinkId, string $participantId): string
    {
        return "proctoring:link:{$practiceLinkId}:id:{$participantId}";
    }

    public function identityKey(string $participantId): string
    {
        return "proctoring:identity:{$participantId}";
    }

    public function registerEntry(stdClass $attempt, ?stdClass $link, int $now): void
    {
        $ttl = $link ? max(86400, ($link->expires_at - $now) + 86400) : 86400 * 7;
        $record = [
            'attempt_id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'practice_link_id' => $attempt->practice_link_id ?? null,
            'participant_id' => $attempt->participant_id ?? null,
            'participant' => $attempt->participant ?? null,
            'entered_at' => $this->localTime($now),
            'strikes' => 0,
            'max_strikes' => $this->maxStrikes(),
            'suspended' => false,
            'suspension_reason' => null,
            'events' => [],
        ];

        $this->cache->write($this->attemptKey((int) $attempt->id), $record, $ttl);

        if (! empty($attempt->practice_link_id) && ! empty($attempt->participant_id)) {
            $linkKey = $this->linkIdentityKey((int) $attempt->practice_link_id, (string) $attempt->participant_id);
            $existing = $this->cache->read($linkKey, []);
            $existing = is_array($existing) ? $existing : [];
            $existing['practice_link_id'] = (int) $attempt->practice_link_id;
            $existing['exam_id'] = (int) $attempt->exam_id;
            $existing['participant_id'] = (string) $attempt->participant_id;
            $existing['participant'] = $attempt->participant ?? null;
            $existing['last_attempt_id'] = (int) $attempt->id;
            $existing['last_entered_at'] = $record['entered_at'];
            $existing['strikes'] = (int) ($existing['strikes'] ?? 0);
            $existing['suspended'] = (bool) ($existing['suspended'] ?? false);
            $existing['events'] = is_array($existing['events'] ?? null) ? $existing['events'] : [];
            $this->cache->write($linkKey, $existing, $ttl);
        }
    }

    public function isSuspendedForLink(int $practiceLinkId, string $participantId): bool
    {
        $cached = $this->cache->read($this->linkIdentityKey($practiceLinkId, $participantId));
        if (is_array($cached) && ($cached['suspended'] ?? false) === true) {
            return true;
        }

        return $this->store->suspended($practiceLinkId, $participantId);
    }

    public function record(stdClass $attempt, string $kind, int $now): array
    {
        $max = $this->maxStrikes();

        $result = $this->store->record($attempt->id, $kind, $now, $this->policy);
        $event = [
            'attempt_id' => (int) $attempt->id,
            'exam_id' => (int) $attempt->exam_id,
            'practice_link_id' => $attempt->practice_link_id ? (int) $attempt->practice_link_id : null,
            'participant_id' => $attempt->participant_id ?? null,
            'participant' => $attempt->participant ?? null,
            'kind' => $kind,
            'label' => self::LABELS[$kind] ?? $kind,
            'strike' => $result['strikes'],
            'suspended' => $result['suspended'],
            'recorded_at' => $this->localTime($now),
            'timestamp' => $now,
        ];

        $ttl = 86400 * 7;
        if (! empty($attempt->practice_link_id)) {

            $link = $this->store->link($attempt->practice_link_id);
            if ($link) {
                $ttl = max(86400, ($link->expires_at - $now) + 86400);
            }
        }

        // Persist per-attempt log in Cache/Redis
        $attemptRecord = $this->cache->read($this->attemptKey((int) $attempt->id), []);
        $attemptRecord = is_array($attemptRecord) ? $attemptRecord : [];
        $attemptEvents = is_array($attemptRecord['events'] ?? null) ? $attemptRecord['events'] : [];
        $attemptEvents[] = $event;
        $attemptRecord = [
            ...$attemptRecord,
            'attempt_id' => (int) $attempt->id,
            'exam_id' => (int) $attempt->exam_id,
            'practice_link_id' => $attempt->practice_link_id ? (int) $attempt->practice_link_id : null,
            'participant_id' => $attempt->participant_id ?? null,
            'participant' => $attempt->participant ?? null,
            'strikes' => $result['strikes'],
            'max_strikes' => $max,
            'suspended' => $result['suspended'],
            'suspension_reason' => $result['suspensionReason'],
            'events' => $attemptEvents,
        ];
        $this->cache->write($this->attemptKey((int) $attempt->id), $attemptRecord, $ttl);

        // Persist per-link + cédula record in Cache/Redis so suspension blocks re-entry on this link
        if (! empty($attempt->practice_link_id) && ! empty($attempt->participant_id)) {
            $linkKey = $this->linkIdentityKey((int) $attempt->practice_link_id, (string) $attempt->participant_id);
            $linkRecord = $this->cache->read($linkKey, []);
            $linkRecord = is_array($linkRecord) ? $linkRecord : [];
            $linkEvents = is_array($linkRecord['events'] ?? null) ? $linkRecord['events'] : [];
            $linkEvents[] = $event;
            $this->cache->write($linkKey, [
                ...$linkRecord,
                'practice_link_id' => (int) $attempt->practice_link_id,
                'exam_id' => (int) $attempt->exam_id,
                'participant_id' => (string) $attempt->participant_id,
                'participant' => $attempt->participant ?? null,
                'last_attempt_id' => (int) $attempt->id,
                'strikes' => $result['strikes'],
                'max_strikes' => $max,
                'suspended' => $result['suspended'],
                'suspended_at' => $result['suspended'] ? $event['recorded_at'] : ($linkRecord['suspended_at'] ?? null),
                'suspension_reason' => $result['suspensionReason'],
                'events' => $linkEvents,
            ], $ttl);
        }

        // Append to global cédula history in Cache/Redis (rolling last 50 events)
        if (! empty($attempt->participant_id)) {
            $idKey = $this->identityKey((string) $attempt->participant_id);
            $history = $this->cache->read($idKey, []);
            $history = is_array($history) ? $history : [];
            $history[] = $event;
            $this->cache->write($idKey, array_slice($history, -50), 86400 * 30);
        }

        return $result;
    }

    public function summary(stdClass $attempt): array
    {

        return $this->policy->decide($this->store->count($attempt->id), (bool) ($attempt->suspended_at ?? null),
            $attempt->suspension_reason ?? null);
    }
}
