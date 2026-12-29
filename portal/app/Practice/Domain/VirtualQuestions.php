<?php

namespace App\Practice\Domain;

use App\Questions\Domain\QuestionText;

final class VirtualQuestions
{
    public static function prepare(object $source): array
    {
        $questions = QuestionText::lines($source->body);
        $answers = array_map('trim', preg_split('/\R/u', trim($source->expected)));
        $items = json_decode($source->details ?? '{}', true)['graph_items'] ?? [];
        if (count($questions) !== count($answers) || array_intersect(['', '-'], $answers)
            || array_filter($items, fn ($item) => ($item['type'] ?? null) !== 'open_ended')) {
            throw new \UnexpectedValueException('Genera un cuestionario virtual con una respuesta esperada por cada pregunta abierta.');
        }

        return [
            'questions' => json_encode($questions, JSON_THROW_ON_ERROR),
            'expected' => implode("\n", $answers),
            'document' => mb_substr((string) $source->document, 0, 32000),
        ];
    }
}
