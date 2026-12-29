<?php

namespace App\Teaching\Application\Ports;

interface BrowseWorkspaceStore
{
    public function attemptsBaseQuery(): object;

    public function availableMonths(): array;

    public function availableCedulas(): array;

    public function availableExams(): array;

    public function availableGroups(): array;

    public function institutionGroupOptions(): array;

    public function institution(int $id): ?object;

    public function institutions(): object;

    public function teachers(): object;

    public function pendingRepresentative(int $id): object;

    public function memberships(int $id): array;

    public function templates(): array;

    public function template(int $id): ?object;

    public function rubrics(): array;

    public function rubric(int $id): string;

    public function filterAttemptStatus(object $query, array $data): object;

    public function filterExam(object $query, array $data): object;

    public function filterMonth(object $query, array $data): object;

    public function filterParticipant(object $query, array $data): object;

    public function filterGroup(object $query, array $data): object;

    public function searchExam(object $query, string $search): object;

    public function searchParticipant(object $query, string $search): object;

    public function searchIdentification(object $query, string $search): object;

    public function sortAttemptDate(object $query, string $direction): object;

    public function filterTeacherStatus(object $query, array $data): object;

    public function filterMembership(object $query, array $data): object;

    public function searchEmail(object $q, string $search): object;

    public function searchTeacher(object $q, string $search): object;

    public function filterActivation(object $query, array $data): object;

    public function searchContact(object $q, string $search): object;

    public function searchRepresentative(object $q, string $search): object;

    public function searchInstitution(object $q, string $search): object;
}
