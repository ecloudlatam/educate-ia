<?php

namespace App\Documents\Domain;

final class DocumentUpload
{
    public const QUEUED = 'queued:upload';

    public const TYPES = ['text/plain', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];

    public static function validate(bool $valid, int $size, string $mime): void
    {
        if (! $valid || $size > 150 * 1024 * 1024 || ! in_array($mime, self::TYPES, true)) {
            throw new \InvalidArgumentException('Archivo inválido');
        }
    }

    public static function failure(?string $options, string $message): array
    {
        $data = json_decode((string) $options, true) ?: [];
        unset($data['pending_path']);
        $data['upload_error'] = mb_substr($message, 0, 240);

        return ['parse_job' => null, 'parse_options' => json_encode($data, JSON_THROW_ON_ERROR)];
    }
}
