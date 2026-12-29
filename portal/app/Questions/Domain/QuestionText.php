<?php

namespace App\Questions\Domain;

final class QuestionText
{
    public static function checkExpected(string $body, ?string $expected): void
    {
        if (trim((string) $expected) === '') {
            return;
        }
        $questions = preg_split('/\R/u', trim($body));
        $answers = preg_split('/\R/u', trim($expected));
        if (count($answers) !== count(array_filter($questions, fn ($q) => trim($q) !== '')) || in_array('', array_map('trim', $answers), true)) {
            throw new \DomainException('Usa una línea por pregunta. Escribe un guion si falta una respuesta.');
        }
    }

    public static function lines(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn ($line) => $line !== ''));
        if (! $lines || count($lines) > 30 || max(array_map('mb_strlen', $lines)) > 500) {
            throw new \DomainException('Usa de 1 a 30 preguntas de hasta 500 caracteres, una por línea.');
        }

        return $lines;
    }
}
