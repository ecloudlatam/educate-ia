<?php

namespace App\Oral\Application;

use App\Oral\Domain\ExamRules;

final readonly class AccessExam
{
    public function __construct(private Ports\ExamStore $store) {}

    public function resolve(string $token, int $now, bool $verified, callable $binding): ?object
    {
        $attempt = $this->store->attempt($token);
        if (! $attempt || $attempt->expires_at <= $now) {
            return null;
        }
        $validLink = ! $attempt->practice_link_id || $this->store->validLink($attempt->practice_link_id);
        if (! ExamRules::accessible($attempt, $verified, $validLink, $binding($attempt->id))) {
            throw new \DomainException('Acceso denegado.');
        }

        return $attempt;
    }

    public function overview(object $attempt): array
    {
        return ['exam' => $this->store->exam($attempt->exam_id), 'proctoring' => $this->store->summary($attempt), 'verified' => (bool) ($attempt->verified_at || $attempt->practice_link_id), 'publicPractice' => (bool) $attempt->practice_link_id, 'participant' => $attempt->participant, 'participantId' => $attempt->participant_id];
    }
}
