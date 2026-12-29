<?php

namespace App\Oral\Application;

final readonly class CheckIdentity
{
    public function __construct(private Ports\ExamStore $store, private Ports\VisionGateway $vision) {}

    public function start(object $attempt): ?array
    {
        if ($attempt->verified_at || $attempt->practice_link_id) {
            return null;
        }

        return $this->vision->session();
    }

    public function verify(object $attempt, ?string $session, string $binding): IdentityResult
    {
        if ($attempt->practice_link_id || ! $session || $attempt->verified_at) {
            return IdentityResult::Conflict;
        }
        $reference = $this->store->reference($attempt->student_id);
        if (! $reference) {
            return IdentityResult::MissingReference;
        }
        $result = $this->vision->verify($reference, $session);
        if (! ($result['verified'] ?? false)) {
            return IdentityResult::Rejected;
        }

        return $this->store->verify($attempt->id, $binding) ? IdentityResult::Verified : IdentityResult::Conflict;
    }
}
