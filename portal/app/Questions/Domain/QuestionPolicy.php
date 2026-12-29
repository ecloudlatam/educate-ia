<?php

namespace App\Questions\Domain;

final class QuestionPolicy
{
    public const QUESTION_TYPES = [
        'multiple_choice' => 'Selectivas / Opción múltiple (A, B, C, D)',
        'open_ended' => 'Abiertas con respuesta esperada',
        'true_false' => 'Verdadero o falso (con justificación)',
        'fill_blank' => 'Completar espacios en blanco',
        'matching' => 'Unir con línea / Relacionar columnas',
        'sequence' => 'Secuencia lógica / Ordenamiento secuencial',
        'image_choice' => 'Opción con imágenes del libro (marcar con X)',
    ];

    public static function selection(array $config): array
    {
        $questionsByType = [];
        $rawByType = is_array($config['questions_by_type'] ?? null) ? $config['questions_by_type'] : [];
        if ($rawByType !== []) {
            $remaining = 30;
            foreach ($rawByType as $type => $qty) {
                if (! isset(self::QUESTION_TYPES[$type]) || $remaining <= 0) {
                    continue;
                }
                $count = max(0, min(15, (int) $qty));
                if ($count <= 0) {
                    continue;
                }
                $count = min($count, $remaining);
                $questionsByType[$type] = $count;
                $remaining -= $count;
            }
        }

        if ($questionsByType !== []) {
            $selectedTypes = array_keys($questionsByType);
            $perType = max($questionsByType);
        } else {
            $selectedTypes = array_values(array_intersect(
                array_keys(self::QUESTION_TYPES),
                $config['question_types'] ?? []
            ));
            if ($selectedTypes === []) {
                throw new \RuntimeException('Selecciona al menos un tipo de pregunta con cantidad mayor a 0.');
            }

            $perType = max(1, min(10, (int) ($config['questions_per_type'] ?? 3)));
            if (count($selectedTypes) * $perType > 30) {
                $perType = max(1, (int) floor(30 / count($selectedTypes)));
            }
            foreach ($selectedTypes as $t) {
                $questionsByType[$t] = $perType;
            }
        }

        $usageMode = in_array($config['usage_mode'] ?? null, ['virtual_exam', 'physical_exam'], true)
            ? (string) $config['usage_mode']
            : 'virtual_exam';
        if ($usageMode === 'virtual_exam' && array_diff($selectedTypes, ['open_ended'])) {
            throw new \InvalidArgumentException('Las llamadas solo admiten preguntas abiertas.');
        }

        return [$selectedTypes, $perType, $questionsByType, $usageMode];
    }

    public static function validate(string $usageMode, array $items): void
    {
        if (! $items || count($items) > 30) {
            throw new \RuntimeException('El cuestionario debe incluir de 1 a 30 preguntas.');
        }
        if ($usageMode === 'virtual_exam') {
            foreach ($items as $item) {
                if (! in_array($item['type'] ?? null, ['open_ended'], true)
                    || trim((string) ($item['compiled_question'] ?? '')) === '' || in_array(trim($item['compiled_answer'] ?? ''), ['', '-'], true)) {
                    throw new \RuntimeException('La IA devolvió una pregunta incompatible con la llamada o sin respuesta. Vuelve a generar.');
                }
            }
        }

    }

    public static function unique(array $items): array
    {
        $deduped = [];
        $seenStems = [];
        foreach ($items as $item) {
            $stemKey = mb_substr(
                trim((string) preg_replace('/[^a-z0-9áéíóúñ]+/u', ' ', mb_strtolower((string) ($item['compiled_question'] ?? '')))),
                0,
                110
            );
            if ($stemKey !== '' && isset($seenStems[$stemKey])) {
                continue;
            }
            if ($stemKey !== '') {
                $seenStems[$stemKey] = true;
            }
            $deduped[] = $item;
        }

        return array_slice($deduped, 0, 30);
    }

    public static function singleLine(string $text, int $maxChars): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);

        return mb_strlen($clean) > $maxChars
            ? rtrim(mb_substr($clean, 0, $maxChars - 1)).'…'
            : $clean;
    }
}
