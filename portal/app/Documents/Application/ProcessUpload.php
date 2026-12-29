<?php

namespace App\Documents\Application;

use App\Documents\Application\Ports\DocumentExtractor;
use App\Documents\Application\Ports\DocumentFiles;
use App\Documents\Application\Ports\DocumentRecords;
use App\Documents\Domain\DocumentUpload;

final readonly class ProcessUpload
{
    public function __construct(private DocumentRecords $records, private DocumentExtractor $extractor, private DocumentFiles $files) {}

    public function execute(int $id, string $path, string $name, array $options): void
    {
        $record = $this->records->queued($id);
        if (! $record) {
            return;
        }
        $stored = json_decode((string) $record->parse_options, true);
        if (($stored['pending_path'] ?? null) !== $path) {
            return;
        }
        $uploaded = $this->extractor->uploadStoredFile($path, $name, $options);
        $this->records->update($id, DocumentUpload::QUEUED, [
            'parse_job' => $uploaded['parse_job'], 'parse_options' => $uploaded['parse_options'],
        ]);
    }

    public function failed(int $id, string $path): void
    {
        $record = $this->records->queued($id);
        if (! $record || (json_decode((string) $record->parse_options, true)['pending_path'] ?? null) !== $path) {
            return;
        }
        if ($this->records->update($id, DocumentUpload::QUEUED,
            DocumentUpload::failure($record->parse_options, 'No se pudo subir el documento al proveedor.'))) {
            $this->files->discard($path);
        }
    }
}
