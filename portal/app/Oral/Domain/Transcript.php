<?php

namespace App\Oral\Domain;

final readonly class Transcript
{
    public function __construct(private array $data) {}

    public function matches(?string $branch): bool
    {
        return ! $branch || ($this->data['branch'] ?? null) === $branch;
    }

    public function text(object $answer, ?object $call): string
    {
        if (! $call) {
            return $this->data['text'];
        }
        $lines = [];
        foreach ($this->data['entries'] ?? [] as $row) {
            if (is_numeric($row['at'] ?? null)) {
                $time = $call->started_at + $row['at'];
                if ($time >= $answer->started_at - 1 && $time <= $answer->closed_at) {
                    $lines[] = $row['text'] ?? '';
                }
            }
        }

        return implode("\n", $lines);
    }

    public function suggestion(): ?array
    {
        $score = $this->data['score'] ?? null;
        $reason = $this->data['reason'] ?? null;

        return is_int($score) && $score >= 0 && $score <= 100 && is_string($reason) && trim($reason) !== ''
            ? ['suggested_grade' => $score, 'suggestion' => $reason] : null;
    }
}
