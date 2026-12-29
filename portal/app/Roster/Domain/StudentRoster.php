<?php

namespace App\Roster\Domain;

final class StudentRoster
{
    /**
     * Extrae pares {identification, name, email} desde texto pegado o CSV/TSV.
     *
     * @return list<array{identification: string, name: ?string, email: ?string}>
     */
    public static function parseText(string $raw): array
    {
        $lines = preg_split('/\R/u', trim($raw)) ?: [];
        $records = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            // Detecta separadores CSV/TSV/punto y coma
            $cells = preg_split('/[;,\t|]+/u', $trimmed) ?: [$trimmed];
            $cells = array_values(array_filter(array_map(fn ($c) => trim((string) $c, " \t\"'"), $cells), fn ($c) => $c !== ''));

            $id = null;
            $email = null;
            $nameParts = [];

            foreach ($cells as $cell) {
                if ($email === null && filter_var($cell, FILTER_VALIDATE_EMAIL)) {
                    $email = mb_strtolower($cell);

                    continue;
                }

                $digits = preg_replace('/\D+/', '', $cell) ?? '';
                if ($id === null && strlen($digits) >= 8 && strlen($digits) <= 16 && strlen($digits) >= strlen($cell) - 3) {
                    $id = $digits;

                    continue;
                }

                // Ignora cabeceras obvias
                if (preg_match('/^(?:c[ée]dula|identificaci[óo]n|id|dni|nombre|nombres|apellidos|estudiante|correo|email|n[úu]mero)$/iu', $cell)) {
                    continue;
                }

                $nameParts[] = $cell;
            }

            // Si no hubo delimitadores claros, busca una cédula/ID de 10 dígitos embebida en la línea
            if ($id === null && preg_match('/\b(\d{10})\b/', $trimmed, $m)) {
                $id = $m[1];
                $rest = trim(preg_replace('/\b'.preg_quote($id, '/').'\b/', '', $trimmed) ?? '');
                $rest = trim($rest, " \t-–—,;|");
                if ($rest !== '' && ! filter_var($rest, FILTER_VALIDATE_EMAIL)) {
                    $nameParts = [$rest];
                }
            }

            if ($id === null) {
                continue;
            }

            $name = $nameParts !== [] ? mb_substr(implode(' ', $nameParts), 0, 160) : null;
            $records[$id] = [
                'identification' => $id,
                'name' => $name,
                'email' => $email,
            ];
        }

        return array_values($records);
    }

    public static function fromPdf(array $rawStudents): array
    {
        $parsed = [];
        foreach ($rawStudents as $item) {
            if (! is_array($item)) {
                continue;
            }
            $digits = preg_replace('/\D+/', '', (string) ($item['identification'] ?? '')) ?? '';
            if (strlen($digits) < 6) {
                continue;
            }
            $parsed[$digits] = [
                'identification' => $digits,
                'name' => trim((string) ($item['name'] ?? '')) !== '' ? trim((string) $item['name']) : null,
                'email' => isset($item['email']) && filter_var($item['email'], FILTER_VALIDATE_EMAIL)
                    ? mb_strtolower(trim((string) $item['email']))
                    : null,
            ];
        }

        return array_values($parsed);
    }

    public static function forSync(array $entries): array
    {
        $rows = [];
        foreach ($entries as $entry) {
            $id = mb_substr(trim((string) ($entry['identification'] ?? '')), 0, 32);
            if ($id === '') {
                continue;
            }
            $rows[$id] ??= ['identification' => $id, 'name' => null, 'email' => null];
            foreach (['name' => 160, 'email' => 255] as $field => $limit) {
                if (! empty($entry[$field])) {
                    $rows[$id][$field] = mb_substr((string) $entry[$field], 0, $limit);
                }
            }
        }

        return array_values($rows);
    }
}
