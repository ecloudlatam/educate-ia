<?php

namespace App\Documents\Infrastructure;

use App\Documents\Application\Ports\IncomingFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class UploadedDocument implements IncomingFile
{
    public function __construct(private UploadedFile $file) {}

    public function valid(): bool
    {
        return $this->file->isValid();
    }

    public function size(): int
    {
        return (int) $this->file->getSize();
    }

    public function mime(): string
    {
        return (string) $this->file->getMimeType();
    }

    public function name(): string
    {
        return $this->file->getClientOriginalName();
    }

    public function contents(): string
    {
        return $this->file->getContent();
    }

    public function stream()
    {
        return $this->file instanceof TemporaryUploadedFile
                ? $this->file->readStream()
                : fopen($this->file->getRealPath(), 'rb');
    }
}
