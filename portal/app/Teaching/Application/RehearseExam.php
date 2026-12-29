<?php

namespace App\Teaching\Application;

use App\Oral\Application\OpenSession;
use App\Practice\Application\FindActiveLink;
use App\Practice\Domain\LinkStatus;

final readonly class RehearseExam
{
    public function __construct(private Ports\TeachingStore $store, private FindActiveLink $links, private OpenSession $sessions) {}

    public function exam(object $user, int $exam): ?object
    {
        return $this->store->exam($user, $exam);
    }

    public function voice(object $user, int $exam): array|RehearsalDenied
    {
        if (! $this->exam($user, $exam)) {
            return RehearsalDenied::Missing;
        }

        return $this->sessions->prepareVoice($exam) ?? RehearsalDenied::VoiceUnavailable;
    }

    private function checkLink(string $token, int $now): ?RehearsalDenied
    {
        return match ($this->links->execute($token, $now)) {
            LinkStatus::Missing => RehearsalDenied::Missing,
            LinkStatus::Ended => RehearsalDenied::Ended,
            default => null,
        };
    }

    public function demo(string $token, int $now): \stdClass|RehearsalDenied
    {
        return $this->checkLink($token, $now) ?? (object) [
            'title' => 'Prueba de llamada',
            'syllabus' => 'Escucha una pregunta de ejemplo y responde en voz alta. Evita compartir datos personales.',
            'questions' => json_encode(['¿Qué actividad disfrutas en tu tiempo libre y por qué?'], JSON_THROW_ON_ERROR),
        ];
    }

    public function demoVoice(string $token, int $now): array|RehearsalDenied
    {
        return $this->checkLink($token, $now) ?? $this->sessions->prepareVoice() ?? RehearsalDenied::VoiceUnavailable;
    }
}
