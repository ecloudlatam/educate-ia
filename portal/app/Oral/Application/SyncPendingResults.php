<?php

namespace App\Oral\Application;

use Psr\Log\LoggerInterface;

final readonly class SyncPendingResults
{
    public function __construct(private Ports\PendingResults $pending, private SyncResults $sync, private LoggerInterface $log) {}

    public function execute(): void
    {
        foreach ($this->pending->attempts() as $id) {
            try {
                $this->sync->execute($id);
            } catch (\Throwable $error) {
                $this->log->warning('Error al importar evaluación oral', ['attempt' => $id, 'type' => $error::class]);
            }
        }
    }
}
