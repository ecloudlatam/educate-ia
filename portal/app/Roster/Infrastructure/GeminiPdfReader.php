<?php

namespace App\Roster\Infrastructure;

use App\Generation\Application\Ports\JsonGenerator;
use App\Roster\Application\Ports\PdfReader;

final readonly class GeminiPdfReader implements PdfReader
{
    public function __construct(private JsonGenerator $gemini) {}

    public function students(string $bytes, string $name, ?int $institutionId, ?int $groupId, ?int $userId): array
    {
        if ($bytes === '' || strlen($bytes) > 15_000_000) {
            return [];
        }

        $res = $this->gemini->generateJson([
            'system' => 'Extraes listados de estudiantes (número de identificación/cédula, nombre completo y correo si existe) desde documentos PDF. Responde exclusivamente en JSON válido.',
            'prompt' => 'Extrae todos los estudiantes que aparezcan en este documento. Devuelve únicamente los registros que tengan número de identificación o cédula (solo dígitos cuando sea cédula).',
            'images' => [[
                'label' => $name,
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

        return is_array($res['data']['students'] ?? null) ? $res['data']['students'] : [];
    }
}
