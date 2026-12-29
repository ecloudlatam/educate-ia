<?php

namespace App\Oral\Application;

use App\Oral\Domain\ExamRules;

final class RunExam
{
    public function __construct(private Ports\ExamStore $store) {}

    public function current(object $attempt): array
    {
        return $this->store->locked($attempt->id, $this->state(...));
    }

    private function state(object $attempt, int $now): array
    {
        if ($attempt->suspended_at) {
            $summary = $this->store->summary($attempt);

            return [
                'finished' => true,
                'suspended' => true,
                'suspensionReason' => $attempt->suspension_reason,
                'strikes' => $summary['strikes'],
                'maxStrikes' => $summary['maxStrikes'],
            ];
        }

        $questions = json_decode($this->store->exam($attempt->exam_id)->questions, true);
        $position = $this->store->position($attempt->id, $now);
        if ($position >= count($questions)) {
            if (! $attempt->finished_at) {
                $this->store->finish($attempt->id, $now);
            }

            return ['finished' => true];
        }
        $answer = $this->store->answer($attempt->id, $position);

        return [
            'finished' => false,
            'position' => $position,
            'total' => count($questions),
            'question' => $questions[$position],
            'deadline' => $answer?->deadline,
            'serverTime' => $now,
        ];

    }

    public function start(object $attempt, array $data, array $session): array
    {
        return $this->store->locked($attempt->id, function ($attempt, $now) use ($data, $session) {
            $state = $this->state($attempt, $now);
            if ($state['finished'] || $data['position'] !== $state['position']) {
                throw new ExamConflict;
            }
            $call = $this->store->call($session['binding']);
            if (! $call) {
                if ($state['deadline'] || $this->store->used($data['conversationId'])) {
                    throw new ExamConflict;
                }
                $this->store->addCall(['attempt_id' => $attempt->id, 'binding' => $session['binding'], 'conversation_id' => $data['conversationId'],
                    'started_at' => max($session['issued'], $now - ($data['elapsed'] ?? 0))]);
            } else {

                if ((int) $call->attempt_id !== $attempt->id || $call->conversation_id !== $data['conversationId']) {
                    throw new ExamConflict;
                }
            }
            if (! $state['deadline']) {
                $this->store->addAnswer(['attempt_id' => $attempt->id, 'position' => $state['position'],
                    'conversation_id' => $data['conversationId'], 'conversation_binding' => $session['binding'],
                    'started_at' => $now, 'deadline' => $now + ExamRules::ANSWER_SECONDS]);
            }

            return $this->state($attempt, $now);
        });
    }

    public function confirm(object $attempt, array $data): array
    {
        return $this->store->locked($attempt->id, function ($attempt, $now) use ($data) {
            $state = $this->state($attempt, $now);
            if (ExamRules::alreadyClosed($state, $data['position'])) {
                return $state;
            }
            if ($state['position'] !== $data['position'] || ! $state['deadline'] || ! $this->store->confirm($attempt->id, $data['position'], $data['conversationId'], $now)) {
                throw new ExamConflict;
            }

            return $this->state($attempt, $now);
        });
    }
}
