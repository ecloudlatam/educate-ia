<?php

namespace App\Services;

use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Set;

class TeachingExamples
{
    private const EXAMPLES = [
        'water' => [
            'title' => 'Ciencias · El ciclo del agua',
            'syllabus' => 'Evaporación, condensación, precipitación y conservación del agua.',
            'scenario' => 'Tu clase observó que un charco desapareció al sol. Explica a un grupo de primaria qué ocurrió y cómo se forman las nubes.',
            'goal' => 'Relacionar los cambios de estado con fenómenos cotidianos.',
            'questions' => "¿Qué ocurrió con el agua del charco cuando salió el sol?\n¿Cómo se forman las gotas de una nube?\n¿Por qué puede volver a llover sobre el mismo lugar?",
            'rubric' => 'Evalúa la explicación científica y su adecuación al público infantil.',
            'criteria' => ['Explica evaporación y condensación sin confundir los estados del agua.', 'Relaciona el charco, las nubes y la lluvia en una secuencia causal.', 'Usa palabras comprensibles y un ejemplo cotidiano.'],
            'points' => [45, 35, 20],
        ],
        'math' => [
            'title' => 'Matemáticas · Descuentos',
            'syllabus' => 'Porcentajes, precio final, descuentos sucesivos y estimación.',
            'scenario' => 'Atiendes una feria escolar. Una mochila cuesta 40 dólares y tiene un descuento del 25 %. Explica el cálculo a una familia.',
            'goal' => 'Calcular el ahorro y justificar la base de cada porcentaje.',
            'questions' => "¿Cuánto dinero ahorra la familia y cómo lo calculaste?\n¿Cuál es el precio final y cómo comprobarías tu respuesta?\nSi se aplica otro 10 % al precio rebajado, ¿cuánto paga la familia?",
            'rubric' => 'Valora tanto los resultados como la explicación del procedimiento.',
            'criteria' => ['Calcula 10 dólares de ahorro y un precio de 30 dólares.', 'Aplica el segundo descuento sobre 30 dólares y obtiene 27.', 'Justifica las operaciones y expresa las cantidades en dólares.'],
            'points' => [40, 40, 20],
        ],
        'service' => [
            'title' => 'Atención al cliente · Pedido retrasado',
            'syllabus' => 'Escucha activa, verificación del pedido y acuerdos de seguimiento.',
            'scenario' => 'Trabajas en soporte. Una persona llama porque su pedido debía llegar ayer. Aún no hay una fecha de entrega confirmada.',
            'goal' => 'Atender el reclamo y acordar un seguimiento sin prometer una entrega incierta.',
            'questions' => "¿Cómo iniciarías la conversación con la persona afectada?\n¿Qué información mínima pedirías para localizar el pedido?\n¿Cómo cerrarías la llamada si todavía no tienes una fecha confirmada?",
            'rubric' => 'Califica las acciones concretas que propone la persona durante la llamada.',
            'criteria' => ['Reconoce la molestia y resume el problema con respeto.', 'Solicita el número de pedido y explica qué verificará.', 'Acuerda un plazo y un canal de seguimiento sin inventar fechas.'],
            'points' => [30, 30, 40],
        ],
    ];

    public static function selector(string $kind): ToggleButtons
    {
        return ToggleButtons::make('example')->label('Elegir ejemplo')
            ->options(['blank' => 'Crear desde cero'] + collect(self::EXAMPLES)->map(fn ($item) => $item['title'])->all())
            ->inline()->live()->default('blank')->dehydrated(false)
            ->helperText('Al cambiar de opción se reemplaza el borrador. Puedes editar todos los campos antes de guardar.')
            ->afterStateUpdated(function (Set $set, ?string $state) use ($kind) {
                foreach (self::fields($kind, $state) as $field => $value) {
                    $set($field, $value);
                }
            });
    }

    public static function fields(string $kind, ?string $id): array
    {
        $item = self::EXAMPLES[$id] ?? null;
        $title = $item['title'] ?? '';
        $criteria = [];
        foreach ($item['criteria'] ?? [] as $i => $criterion) {
            $criteria[] = ['description' => $criterion, 'points' => $item['points'][$i]];
        }
        $reference = ['expected' => match ($id) {
            'water' => "El agua se evaporó con el calor del sol.\nEl vapor se enfría y se condensa en gotas.\nEl agua vuelve en forma de precipitación.",
            'math' => "Ahorra 10 dólares.\nPaga 30 dólares.\nPaga 27 dólares.",
            'service' => "Escuchar y reconocer la molestia.\nPedir el número del pedido.\nAcordar plazo y canal para informar avances.",
            default => '',
        }, 'document' => $item['syllabus'] ?? ''];
        if ($kind === 'exam') {
            return [
                ...$reference, 'title' => $title, 'syllabus' => $item['syllabus'] ?? '',
                'scenario_template' => null, 'questions_template' => null, 'rubric_template' => null,
                'scenario' => self::content(self::fields('scenario', $id)),
                'questions' => $item['questions'] ?? '',
                'rubric' => self::content(self::fields('rubric', $id)),
            ];
        }
        $data = ['title' => $title, 'body' => $item[$kind] ?? ''];
        if ($kind === 'questions') {
            $data += $reference;
        }
        if ($kind === 'scenario') {
            $data['goal'] = $item['goal'] ?? '';
        }
        if ($kind === 'rubric') {
            $data['criteria'] = $criteria;
        }

        return $data;
    }

    public static function content(array $data): string
    {
        $lines = [$data['body']];
        if (filled($data['goal'] ?? null)) {
            $lines[] = 'Objetivo · '.$data['goal'];
        }
        foreach ($data['criteria'] ?? [] as $row) {
            $lines[] = $row['points'].' puntos · '.$row['description'];
        }

        return implode("\n", $lines);
    }
}
