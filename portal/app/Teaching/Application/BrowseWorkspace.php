<?php

namespace App\Teaching\Application;

final readonly class BrowseWorkspace
{
    public function __construct(private Ports\BrowseWorkspaceStore $store) {}

    public function attemptsBaseQuery(): object
    {
        return $this->store->attemptsBaseQuery();
    }

    public function availableMonths(): array
    {
        return $this->store->availableMonths();
    }

    public function availableCedulas(): array
    {
        return $this->store->availableCedulas();
    }

    public function availableExams(): array
    {
        return $this->store->availableExams();
    }

    public function availableGroups(): array
    {
        return $this->store->availableGroups();
    }

    public function institutionGroupOptions(): array
    {
        return $this->store->institutionGroupOptions();
    }

    public function institution(int $id): ?object
    {
        return $this->store->institution($id);
    }

    public function institutions(): object
    {
        return $this->store->institutions();
    }

    public function teachers(): object
    {
        return $this->store->teachers();
    }

    public function pendingRepresentative(int $id): object
    {
        return $this->store->pendingRepresentative($id);
    }

    public function memberships(int $id): array
    {
        return $this->store->memberships($id);
    }

    public function templates(): array
    {
        return $this->store->templates();
    }

    public function template(int $id): ?object
    {
        return $this->store->template($id);
    }

    public function rubrics(): array
    {
        return $this->store->rubrics();
    }

    public function rubric(int $id): string
    {
        return $this->store->rubric($id);
    }

    public function filterAttemptStatus(object $query, array $data): object
    {
        return $this->store->filterAttemptStatus($query, $data);
    }

    public function filterExam(object $query, array $data): object
    {
        return $this->store->filterExam($query, $data);
    }

    public function filterMonth(object $query, array $data): object
    {
        return $this->store->filterMonth($query, $data);
    }

    public function filterParticipant(object $query, array $data): object
    {
        return $this->store->filterParticipant($query, $data);
    }

    public function filterGroup(object $query, array $data): object
    {
        return $this->store->filterGroup($query, $data);
    }

    public function searchExam(object $query, string $search): object
    {
        return $this->store->searchExam($query, $search);
    }

    public function searchParticipant(object $query, string $search): object
    {
        return $this->store->searchParticipant($query, $search);
    }

    public function searchIdentification(object $query, string $search): object
    {
        return $this->store->searchIdentification($query, $search);
    }

    public function sortAttemptDate(object $query, string $direction): object
    {
        return $this->store->sortAttemptDate($query, $direction);
    }

    public function filterTeacherStatus(object $query, array $data): object
    {
        return $this->store->filterTeacherStatus($query, $data);
    }

    public function filterMembership(object $query, array $data): object
    {
        return $this->store->filterMembership($query, $data);
    }

    public function searchEmail(object $q, string $search): object
    {
        return $this->store->searchEmail($q, $search);
    }

    public function searchTeacher(object $q, string $search): object
    {
        return $this->store->searchTeacher($q, $search);
    }

    public function filterActivation(object $query, array $data): object
    {
        return $this->store->filterActivation($query, $data);
    }

    public function searchContact(object $q, string $search): object
    {
        return $this->store->searchContact($q, $search);
    }

    public function searchRepresentative(object $q, string $search): object
    {
        return $this->store->searchRepresentative($q, $search);
    }

    public function searchInstitution(object $q, string $search): object
    {
        return $this->store->searchInstitution($q,$search);
    }
}
