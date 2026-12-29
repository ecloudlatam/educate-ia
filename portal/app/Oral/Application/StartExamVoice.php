<?php

namespace App\Oral\Application;

final readonly class StartExamVoice
{
    public function __construct(private RunExam $run, private OpenSession $sessions) {}

    public function execute(object $attempt): ?array
    {
        $state = $this->run->current($attempt);
        if ($state['finished'] || $state['deadline']) {
            throw new ExamConflict;
        }

        return $this->sessions->prepareVoice($attempt->exam_id);
    }
}
