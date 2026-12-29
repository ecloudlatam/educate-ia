<?php

namespace App\Documents\Application;

use Psr\Log\LoggerInterface;

final readonly class ProcessPendingDocuments
{
    public function __construct(private Ports\DocumentRecords $records, private RefreshDocument $refresh, private LoggerInterface $log) {}

    public function execute(): void
    {
        foreach ($this->records->pending() as $material) {
            try {
                $this->refresh->execute($material);
            } catch (\Throwable $error) {
                $this->log->warning('Error al procesar documento', ['material' => $material->id, 'type' => $error::class]);
            }
        }
    }
}
