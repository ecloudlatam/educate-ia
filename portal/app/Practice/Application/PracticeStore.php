<?php

namespace App\Practice\Application;

interface PracticeStore
{
    public function activeLink(string $token): \stdClass;

    public function examTitle(int $examId): ?string;

    public function suspended(int $linkId, string $id): bool;

    public function member(int $groupId, string $id): bool;

    public function start(\stdClass $link, string $name, string $id): AttemptAccess;
}
