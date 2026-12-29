<?php

namespace App\Practice\Application;

final readonly class ShowPractice
{
    public function __construct(private PracticeStore $store) {}

    public function execute(string $token): array
    {
        $link = $this->store->activeLink($token);
        $exam = (object) ['title' => $this->store->examTitle($link->exam_id)];

        return compact('link', 'exam', 'token');
    }
}
