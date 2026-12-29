<?php

namespace App\Practice\Application;

use App\Practice\Domain\PracticePublication;

final readonly class PublishPractice
{
    public function __construct(private PublicationStore $store) {}

    public function execute(int $id, int $hours, ?int $groupId): string|PublicationDenied
    {
        $publication = new PracticePublication($id, $hours, $groupId > 0 ? $groupId : null);
        if (! $this->store->canPublish() || ! $publication->validDuration()) {
            return PublicationDenied::Forbidden;
        }
        if (! $this->store->hasExam($id)) {
            return PublicationDenied::MissingExam;
        }
        if ($publication->groupId !== null && ! $this->store->hasGroup($publication->groupId)) {
            return PublicationDenied::Forbidden;
        }

        return $this->store->issue($publication);
    }
}
