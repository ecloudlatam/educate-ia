<?php

namespace App\Documents\Application;

use App\Documents\Application\Ports\DocumentExtractor;
use App\Documents\Application\Ports\DocumentRecords;
use App\Documents\Domain\DocumentUpload;
use App\Documents\Domain\ExtractionFailed;

final readonly class RefreshDocument
{
    public function __construct(private DocumentExtractor $extractor, private BuildDocumentIndex $index,
        private DocumentRecords $records) {}

    public function result(string $job, ?object $material): ?array
    {
        return $this->extractor->collect($job, $material,
            fn (array $pages, callable $ready) => $this->index->indexPages((int) $material->id, $pages, microtime(true) + 90, $ready));
    }

    public function execute(object $material): void
    {
        $job = (string) $material->parse_job;
        if ($job === '' || $job === DocumentUpload::QUEUED) {
            return;
        }
        try {
            $result = $this->result($job, $material);
        } catch (ExtractionFailed $error) {
            $this->records->update($material->id, $job, DocumentUpload::failure($material->parse_options, $error->getMessage()));
            throw $error;
        }
        if ($result !== null) {
            $this->records->update($material->id, $job, [...$result, 'parse_job' => null]);
        }
    }
}
