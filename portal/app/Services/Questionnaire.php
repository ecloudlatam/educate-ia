<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class Questionnaire
{
    public function upload(TemporaryUploadedFile $file, array $options = []): array
    {
        return app(IngestionClient::class)->request('upload', $options, $file);
    }

    public function result(string $job, ?object $material = null): ?array
    {
        return app(IngestionClient::class)->request('result', [
            'job' => $job,
            'materialId' => $material?->id,
        ]);
    }

    public static function checkExpected(string $body, ?string $expected): void
    {
        if (blank($expected)) {
            return;
        }
        $questions = preg_split('/\R/u', trim($body));
        $answers = preg_split('/\R/u', trim($expected));
        if (count($answers) !== count(array_filter($questions, fn($q) => trim($q) !== '')) || in_array('', array_map('trim', $answers), true)) {
            throw ValidationException::withMessages(['mountedActionsData.0.expected' => 'Usa una línea por pregunta. Escribe un guion si falta una respuesta.']);
        }
    }

    /**
     * @return list<string>
     */
    public static function validate(string $text, string $key = 'questions'): array
    {
        $lines = collect(preg_split('/\R/u', $text))->map(fn($line) => trim($line))->reject(fn($line) => $line === '')->values();
        if ($lines->isEmpty() || $lines->count() > 30 || $lines->contains(fn($line) => mb_strlen($line) > 500)) {
            throw ValidationException::withMessages([$key => 'Usa de 1 a 30 preguntas de hasta 500 caracteres, una por línea.']);
        }

        return $lines->all();
    }
}
