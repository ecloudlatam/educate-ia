<?php

namespace App\Teaching\Application\Ports;

interface ListExamsStore
{
    public function table(): object;

    public function filterGroup(object $query, array $data): object;

    public function searchAuthor(object $q, string $search): object;

    public function searchGroup(object $q, string $search): object;

    public function searchExam(object $q, string $search): object;
}
