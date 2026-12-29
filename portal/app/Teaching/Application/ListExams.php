<?php

namespace App\Teaching\Application;

final readonly class ListExams
{
    public function __construct(private Ports\ListExamsStore $store) {}

    public function table(): object
    {
        return $this->store->table();
    }

    public function filterGroup(object $query, array $data): object
    {
        return $this->store->filterGroup($query, $data);
    }

    public function searchAuthor(object $q, string $search): object
    {
        return $this->store->searchAuthor($q, $search);
    }

    public function searchGroup(object $q, string $search): object
    {
        return $this->store->searchGroup($q, $search);
    }

    public function searchExam(object $q, string $search): object
    {
        return $this->store->searchExam($q, $search);
    }
}
