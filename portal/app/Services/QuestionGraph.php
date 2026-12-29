<?php

namespace App\Services;

use App\Questions\Application\GenerateQuestionnaire;
use App\Questions\Domain\QuestionPolicy;

final readonly class QuestionGraph
{
    public const QUESTION_TYPES = QuestionPolicy::QUESTION_TYPES;

    /**
     * Tipos de pregunta habilitados en la interfaz del Generador de Preguntas (sin imágenes por ahora).
     */
    public const GENERATOR_QUESTION_TYPES = [
        'multiple_choice' => 'Opción múltiple (A, B, C, D)',
        'true_false' => 'Verdadero o falso (con justificación)',
        'open_ended' => 'Abiertas con respuesta esperada',
        'fill_blank' => 'Completar espacios en blanco',
        'matching' => 'Relacionar columnas / Unir con línea',
        'sequence' => 'Secuencia lógica / Ordenamiento',
    ];

    public function __construct(private GenerateQuestionnaire $generate) {}

    public function run(array $config): array
    {
        return $this->generate->execute($config);
    }
}
