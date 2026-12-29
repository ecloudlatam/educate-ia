<?php

namespace App\Services;

use App\Documents\Application\Ports\DocumentFiles;
use App\Documents\Application\RefreshDocument;
use App\Documents\Domain\DocumentUpload;
use App\Documents\Infrastructure\MineruExtractor;
use App\Documents\Infrastructure\UploadedDocument;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Compatibility adapter for existing callers and serialized upload jobs. */
final readonly class DocumentIngestion
{
    public const QUEUED_UPLOAD_STATE = DocumentUpload::QUEUED;

    public const MAX_PAGES_PER_TASK = MineruExtractor::MAX_PAGES_PER_TASK;

    public const MAX_IMAGES_PER_BOOK = MineruExtractor::MAX_IMAGES_PER_BOOK;

    public function __construct(private DocumentFiles $files, private MineruExtractor $mineru,
        private RefreshDocument $refresh) {}

    public function stageUpload(UploadedFile $file, array $options = []): array
    {
        return $this->files->stage(new UploadedDocument($file), $options);
    }

    public function countPdfPages(string $absolutePath): int
    {
        return $this->mineru->countPdfPages($absolutePath);
    }

    public function upload(UploadedFile $file, array $options = []): array
    {
        return $this->mineru->upload($file, $options);
    }

    public function uploadStoredFile(string $storagePath, string $originalName, array $options = []): array
    {
        return $this->mineru->uploadStoredFile($storagePath, $originalName, $options);
    }

    public function result(string $job, ?object $material = null): ?array
    {
        return $this->refresh->result($job, $material);
    }
}
