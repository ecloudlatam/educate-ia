<?php

namespace App\Proctoring\Domain;

final class PresencePolicy
{
    private static function first(array $values, callable $matches): mixed
    {
        foreach ($values as $value) {
            if ($matches($value)) {
                return $value;
            }
        }

        return null;
    }

    public static function evaluate(array $result, array $previous, int $now): array
    {
        $people = (int) ($result['people'] ?? 0);
        $detections = is_array($result['detections'] ?? null) ? $result['detections'] : [];
        $prohibited = is_array($result['prohibited'] ?? null) ? $result['prohibited'] : [];
        $immediateProhibited = ['cell_phone', 'book', 'laptop'];
        $accessoryProhibited = ['cap', 'sunglasses', 'headphones'];
        $immediateKind = self::first($prohibited, fn ($item) => in_array($item, $immediateProhibited, true));
        $accessoryKind = self::first($prohibited, fn ($item) => in_array($item, $accessoryProhibited, true));
        $kind = match (true) {
            $people === 0 => 'out_of_frame',
            $people > 1 => 'multiple_people',
            default => null,
        };
        $center = $result['center'] ?? null;
        $recent = $now - ($previous['at'] ?? 0) <= 8;
        $tooFar = false;
        $personBox = self::first($detections, fn ($det) => ($det['kind'] ?? 'person') === 'person' && isset($det['box']) && count($det['box']) === 4);
        if ($people === 1 && $personBox) {
            [$x1, $y1, $x2, $y2] = $personBox['box'];
            $tooFar = ($y2 - $y1) < 0.22 && ($x2 - $x1) < 0.14;
        }
        // Compara el centro normalizado de la persona entre muestras consecutivas o si se alejó demasiado.
        $movement = ($recent && $center && ($previous['center'] ?? null)
            && hypot($center[0] - $previous['center'][0], $center[1] - $previous['center'][1]) > 0.25)
            || ($tooFar && ($previous['too_far'] ?? false) && $recent);
        $repeated = $kind && ($previous['kind'] ?? null) === $kind && $recent;
        $repeatedAccessory = $accessoryKind && ($previous['accessory'] ?? null) === $accessoryKind && $recent;
        $alert = $immediateKind ?: ($repeatedAccessory ? $accessoryKind : ($movement ? 'movement' : ($repeated ? $kind : null)));

        return ['record' => (bool) ($alert && (! $recent || ($previous['logged'] ?? null) !== $alert)),
            'sample' => [
                'kind' => $kind,
                'accessory' => $accessoryKind,
                'at' => $now,
                'logged' => $alert,
                'center' => $center,
                'too_far' => $tooFar,
            ],
            'response' => [
                'warning' => $alert,
                'people' => $people,
                'prohibited' => $prohibited,
                'detections' => $detections,
            ]];
    }
}
