<?php

namespace App\Generation\Application\Ports;

interface JsonGenerator
{
    /**
     * Ejecuta una llamada estructurada a Gemini y registra siempre el consumo exacto de tokens en api_consumptions.
     *
     * @param  array{
     *     prompt: string,
     *     system?: string,
     *     schema?: array<string, mixed>,
     *     images?: list<array{mime_type: string, data_base64: string, label?: string}>,
     *     extracted_type: string,
     *     institution_id?: int|null,
     *     group_id?: int|null,
     *     user_id?: int|null,
     *     material_id?: int|null,
     *     model?: string|null,
     *     temperature?: float
     * }  $request
     * @return array{data: array<string, mixed>, prompt_tokens: int, completion_tokens: int, total_tokens: int, log_id: int}
     */
    public function generateJson(array $request): array;
}
