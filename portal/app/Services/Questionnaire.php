<?php

namespace App\Services;

use App\Questions\Domain\QuestionText;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class Questionnaire
{
    public function __construct(private DocumentIngestion $documents) {}

    public function upload(TemporaryUploadedFile $file, array $options = []): array
    {
        return $this->documents->upload($file, $options);
    }

    public function result(string $job, ?object $material = null): ?array
    {
        return $this->documents->result($job, $material);
    }

    public static function checkExpected(string $body, ?string $expected): void
    {
        try {
            QuestionText::checkExpected($body, $expected);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages(['mountedActionsData.0.expected' => $e->getMessage()]);
        }
    }

    public static function validate(string $text, string $key = 'questions'): array
    {
        try {
            return QuestionText::lines($text);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages([$key => $e->getMessage()]);
        }
    }
}
