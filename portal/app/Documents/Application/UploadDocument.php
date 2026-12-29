<?php

namespace App\Documents\Application;

use App\Documents\Application\Ports\DocumentFiles;
use App\Documents\Application\Ports\DocumentRecords;
use App\Documents\Application\Ports\IncomingFile;
use App\Documents\Application\Ports\UploadQueue;
use Throwable;

final readonly class UploadDocument
{
    public function __construct(private DocumentFiles $files, private DocumentRecords $records,
        private ProcessUpload $processor, private UploadQueue $queue, private BuildDocumentIndex $index) {}

    /** Returns true when processing continues in the queue. */
    public function execute(string $title, IncomingFile $file, string $tier): bool
    {
        $staged = $this->files->stage($file, ['tier' => $tier, 'extract_images' => true]);
        $path = $staged['pending_path'] ?? null;
        try {
            $record = $this->records->create($title, array_intersect_key($staged,
                array_flip(['body', 'document', 'parse_job', 'parse_options'])));
        } catch (Throwable $error) {
            if ($path !== null) {
                $this->files->discard($path);
            }
            throw $error;
        }
        if ($path !== null) {
            try {
                $this->queue->dispatch($record, $staged);
            } catch (Throwable $error) {
                $this->processor->failed($record->id, $path);
                throw $error;
            }

            return true;
        }
        $this->index->indexPlainText($record->id, (string) $staged['document']);

        return false;
    }
}
