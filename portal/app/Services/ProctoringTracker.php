<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

class ProctoringTracker
{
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
        return max(1, (int) config('exam.max_strikes', 3));
    }

    private function store(): Repository
    {
        $configured = config('exam.proctoring_store');
        if ($configured) {
            try {
                return Cache::store($configured);
            } catch (Throwable) {
                // Fallback to default cache store when Redis is unavailable locally.
            }
        }

        return Cache::store(config('cache.default'));
    }

    private function read(string $key, mixed $default = null): mixed
    {
        try {
            return $this->store()->get($key, $default);
        } catch (Throwable) {
            return Cache::store('array')->get($key, $default);
        }
    }

    private function write(string $key, mixed $value, int $ttlSeconds): void
    {
        $ttl = max(300, $ttlSeconds);
        try {
            $this->store()->put($key, $value, $ttl);
        } catch (Throwable) {
            Cache::store('array')->put($key, $value, $ttl);
        }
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

    public function registerEntry(stdClass $attempt, ?stdClass $link = null): void
    {
        $now = now()->timestamp;
        $ttl = $link ? max(86400, ($link->expires_at - $now) + 86400) : 86400 * 7;
        $record = [
            'attempt_id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'practice_link_id' => $attempt->practice_link_id ?? null,
            'participant_id' => $attempt->participant_id ?? null,
            'participant' => $attempt->participant ?? null,
            'entered_at' => now()->timezone('America/Guayaquil')->toIso8601String(),
            'strikes' => 0,
            'max_strikes' => $this->maxStrikes(),
            'suspended' => false,
            'suspension_reason' => null,
            'events' => [],
        ];

        $this->write($this->attemptKey((int) $attempt->id), $record, $ttl);

        if (! empty($attempt->practice_link_id) && ! empty($attempt->participant_id)) {
            $linkKey = $this->linkIdentityKey((int) $attempt->practice_link_id, (string) $attempt->participant_id);
            $existing = $this->read($linkKey, []);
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
            $this->write($linkKey, $existing, $ttl);
        }
    }

    public function isSuspendedForLink(int $practiceLinkId, string $participantId): bool
    {
        $cached = $this->read($this->linkIdentityKey($practiceLinkId, $participantId));
        if (is_array($cached) && ($cached['suspended'] ?? false) === true) {
            return true;
        }

        return DB::table('attempts')
            ->where('practice_link_id', $practiceLinkId)
            ->where('participant_id', $participantId)
            ->whereNotNull('suspended_at')
            ->exists();
    }

    public function record(stdClass $attempt, string $kind): array
    {
        $now = now()->timestamp;
        $max = $this->maxStrikes();

        $result = DB::transaction(function () use ($attempt, $kind, $now, $max) {
            $locked = DB::table('attempts')->lockForUpdate()->find($attempt->id);
            $count = DB::table('camera_warnings')->where('attempt_id', $attempt->id)->count() + 1;

            DB::table('camera_warnings')->insert([
                'attempt_id' => $attempt->id,
                'kind' => $kind,
                'strike' => $count,
                'observed_at' => $now,
            ]);

            $suspended = (bool) $locked->suspended_at || $count >= $max;
            $reason = $locked->suspension_reason;

            if ($suspended && ! $locked->suspended_at) {
                $reason = $kind;
                DB::table('attempts')->where('id', $attempt->id)->update([
                    'suspended_at' => $now,
                    'suspension_reason' => $reason,
                    'finished_at' => $locked->finished_at ?? $now,
                ]);
                DB::table('answers')
                    ->where('attempt_id', $attempt->id)
                    ->whereNull('closed_at')
                    ->update(['closed_at' => $now, 'closed_by' => 'suspended']);
            }

            return [
                'strikes' => $count,
                'maxStrikes' => $max,
                'suspended' => $suspended,
                'suspensionReason' => $reason,
            ];
        }, 3);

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
            'recorded_at' => now()->timezone('America/Guayaquil')->toIso8601String(),
            'timestamp' => $now,
        ];

        $ttl = 86400 * 7;
        if (! empty($attempt->practice_link_id)) {
            $link = DB::table('practice_links')->find($attempt->practice_link_id, ['expires_at']);
            if ($link) {
                $ttl = max(86400, ($link->expires_at - $now) + 86400);
            }
        }

        // Persist per-attempt log in Cache/Redis
        $attemptRecord = $this->read($this->attemptKey((int) $attempt->id), []);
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
        $this->write($this->attemptKey((int) $attempt->id), $attemptRecord, $ttl);

        // Persist per-link + cédula record in Cache/Redis so suspension blocks re-entry on this link
        if (! empty($attempt->practice_link_id) && ! empty($attempt->participant_id)) {
            $linkKey = $this->linkIdentityKey((int) $attempt->practice_link_id, (string) $attempt->participant_id);
            $linkRecord = $this->read($linkKey, []);
            $linkRecord = is_array($linkRecord) ? $linkRecord : [];
            $linkEvents = is_array($linkRecord['events'] ?? null) ? $linkRecord['events'] : [];
            $linkEvents[] = $event;
            $this->write($linkKey, [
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
            $history = $this->read($idKey, []);
            $history = is_array($history) ? $history : [];
            $history[] = $event;
            $this->write($idKey, array_slice($history, -50), 86400 * 30);
        }

        return $result;
    }

    public function summary(stdClass $attempt): array
    {
        $max = $this->maxStrikes();
        $strikes = DB::table('camera_warnings')->where('attempt_id', $attempt->id)->count();
        $suspended = (bool) ($attempt->suspended_at ?? null) || $strikes >= $max;

        return [
            'strikes' => $strikes,
            'maxStrikes' => $max,
            'suspended' => $suspended,
            'suspensionReason' => $attempt->suspension_reason ?? null,
        ];
    }
}
