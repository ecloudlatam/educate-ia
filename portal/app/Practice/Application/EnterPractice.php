<?php

namespace App\Practice\Application;

final readonly class EnterPractice
{
    public function __construct(private PracticeStore $store, private VerifyIdentity $verify) {}

    public function execute(string $token, string $id): AttemptAccess|EntryDenied
    {
        $link = $this->store->activeLink($token);
        if ($denied = $this->denial($link, $id)) {
            return $denied;
        }
        try {
            $name = $this->verify->execute($id);
        } catch (IdentityUnavailable) {
            return EntryDenied::Unavailable;
        }
        if ($name === null) {
            return EntryDenied::InvalidIdentity;
        }

        // Access can change while the external provider responds.
        $link = $this->store->activeLink($token);

        return $this->denial($link, $id) ?? $this->store->start($link, $name, $id);
    }

    private function denial(\stdClass $link, string $id): ?EntryDenied
    {
        if ($this->store->suspended($link->id, $id)) {
            return EntryDenied::Suspended;
        }
        if (! empty($link->student_group_id) && ! $this->store->member($link->student_group_id, $id)) {
            return EntryDenied::OutsideGroup;
        }

        return null;
    }
}
