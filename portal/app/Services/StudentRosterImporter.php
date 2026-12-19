<?php

namespace App\Services;

use App\Models\StudentGroup;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class StudentRosterImporter
{
    public function __construct(private GeminiClient $gemini) {}

    /**
     * Extrae pares {identification, name, email} desde texto pegado o CSV/TSV.
     *
     * @return list<array{identification: string, name: ?string, email: ?string}>
     */
    public function parseText(string $raw): array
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

    /**
     * Extrae nómina desde archivo CSV, TXT, XLSX (local, 0 créditos) o PDF (vía Gemini estructurado).
     *
     * @return list<array{identification: string, name: ?string, email: ?string}>
     */
    public function parseFile(TemporaryUploadedFile $file, ?int $institutionId = null, ?int $groupId = null, ?int $userId = null): array
    {
        $ext = mb_strtolower((string) $file->getClientOriginalExtension());
        $mime = (string) $file->getMimeType();

        if (in_array($ext, ['csv', 'txt'], true) || str_starts_with($mime, 'text/')) {
            return $this->parseText((string) $file->get());
        }

        if ($ext === 'xlsx' || $mime === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') {
            return $this->parseXlsx((string) $file->getRealPath());
        }

        if ($ext === 'pdf' || $mime === 'application/pdf') {
            return $this->parsePdfWithGemini($file, $institutionId, $groupId, $userId);
        }

        return $this->parseText((string) $file->get());
    }

    /**
     * Inserta o actualiza los estudiantes en `student_group_members` sin duplicados.
     *
     * @param  list<array{identification: string, name: ?string, email: ?string}>  $entries
     * @return array{inserted: int, updated: int, total: int}
     */
    public function syncEntries(StudentGroup $group, array $entries): array
    {
        $inserted = 0;
        $updated = 0;

        DB::transaction(function () use ($group, $entries, &$inserted, &$updated): void {
            foreach ($entries as $entry) {
                $id = trim((string) ($entry['identification'] ?? ''));
                if ($id === '') {
                    continue;
                }

                $existing = DB::table('student_group_members')
                    ->where('student_group_id', $group->id)
                    ->where('identification', $id)
                    ->first();

                if ($existing) {
                    $patch = ['updated_at' => now()];
                    if (! empty($entry['name'])) {
                        $patch['name'] = mb_substr((string) $entry['name'], 0, 160);
                    }
                    if (! empty($entry['email'])) {
                        $patch['email'] = mb_substr((string) $entry['email'], 0, 255);
                    }
                    DB::table('student_group_members')->where('id', $existing->id)->update($patch);
                    $updated++;
                } else {
                    DB::table('student_group_members')->insert([
                        'student_group_id' => $group->id,
                        'identification' => mb_substr($id, 0, 32),
                        'name' => ! empty($entry['name']) ? mb_substr((string) $entry['name'], 0, 160) : null,
                        'email' => ! empty($entry['email']) ? mb_substr((string) $entry['email'], 0, 255) : null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $inserted++;
                }
            }
        });

        return [
            'inserted' => $inserted,
            'updated' => $updated,
            'total' => $inserted + $updated,
        ];
    }

    /**
     * Lector ligero de hojas XLSX usando ZipArchive nativo de PHP (0 créditos, sin dependencias externas).
     *
     * @return list<array{identification: string, name: ?string, email: ?string}>
     */
    private function parseXlsx(string $path): array
    {
        if ($path === '' || ! class_exists(\ZipArchive::class)) {
            return [];
        }

        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }

        try {
            $sharedStrings = [];
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXml !== false) {
                $sx = @simplexml_load_string($sharedXml);
                if ($sx !== false) {
                    foreach ($sx->si as $si) {
                        $text = '';
                        if (isset($si->t)) {
                            $text = (string) $si->t;
                        } else {
                            foreach ($si->r as $run) {
                                $text .= (string) $run->t;
                            }
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }

            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false) {
                return [];
            }
            $sheet = @simplexml_load_string($sheetXml);
            if ($sheet === false || ! isset($sheet->sheetData->row)) {
                return [];
            }

            $lines = [];
            foreach ($sheet->sheetData->row as $row) {
                $rowCells = [];
                foreach ($row->c as $cell) {
                    $type = (string) ($cell['t'] ?? '');
                    $val = (string) ($cell->v ?? '');
                    if ($type === 's' && isset($sharedStrings[(int) $val])) {
                        $val = $sharedStrings[(int) $val];
                    } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                        $val = (string) $cell->is->t;
                    }
                    if (trim($val) !== '') {
                        $rowCells[] = trim($val);
                    }
                }
                if ($rowCells !== []) {
                    $lines[] = implode(' | ', $rowCells);
                }
            }

            return $this->parseText(implode("\n", $lines));
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<array{identification: string, name: ?string, email: ?string}>
     */
    private function parsePdfWithGemini(TemporaryUploadedFile $file, ?int $institutionId, ?int $groupId, ?int $userId): array
    {
        $bytes = (string) $file->get();
        if ($bytes === '' || strlen($bytes) > 15_000_000) {
            return [];
        }

        $res = $this->gemini->generateJson([
            'system' => 'Extraes listados de estudiantes (número de identificación/cédula, nombre completo y correo si existe) desde documentos PDF. Responde exclusivamente en JSON válido.',
            'prompt' => 'Extrae todos los estudiantes que aparezcan en este documento. Devuelve únicamente los registros que tengan número de identificación o cédula (solo dígitos cuando sea cédula).',
            'images' => [[
                'label' => $file->getClientOriginalName(),
                'mime_type' => 'application/pdf',
                'data_base64' => base64_encode($bytes),
            ]],
            'schema' => [
                'type' => 'OBJECT',
                'required' => ['students'],
                'properties' => [
                    'students' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'required' => ['identification'],
                            'properties' => [
                                'identification' => ['type' => 'STRING'],
                                'name' => ['type' => 'STRING'],
                                'email' => ['type' => 'STRING'],
                            ],
                        ],
                    ],
                ],
            ],
            'extracted_type' => 'Importación de nómina de estudiantes (PDF)',
            'institution_id' => $institutionId,
            'group_id' => $groupId,
            'user_id' => $userId,
        ]);

        $rawStudents = is_array($res['data']['students'] ?? null) ? $res['data']['students'] : [];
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
                'name' => filled($item['name'] ?? null) ? trim((string) $item['name']) : null,
                'email' => filled($item['email'] ?? null) && filter_var($item['email'], FILTER_VALIDATE_EMAIL)
                    ? mb_strtolower(trim((string) $item['email']))
                    : null,
            ];
        }

        return array_values($parsed);
    }
}
