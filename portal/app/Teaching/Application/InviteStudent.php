<?php

namespace App\Teaching\Application;

use App\Teaching\Domain\Assessment;

final readonly class InviteStudent
{
    public function __construct(
        private Ports\TeachingStore $store,
        private Ports\InvitationLinks $links,
        private Ports\ExamMailer $mail,
    ) {}

    /** @return array{url:string,sent:bool}|null */
    public function execute(object $user, int $exam, int $student, bool $email): ?array
    {
        if ($email && ! $this->mail->configured()) {
            throw new MailUnavailable;
        }

        if (! $this->store->exam($user, $exam)) {
            return null;
        }
        $record = $this->store->student($user->institution_id, $student);
        if (! $record) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $url = $this->links->url($token);
        $now = $this->links->now();
        $this->store->invite($exam, $record->id, hash('sha256', $token), $now, $now + Assessment::INVITATION_SECONDS);

        return ['url' => $url, 'sent' => $email && $this->mail->send($record->email, $url)];
    }
}
