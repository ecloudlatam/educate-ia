<?php

namespace App\Console\Commands;

use App\Documents\Application\ProcessPendingDocuments;
use Illuminate\Console\Command;

final class ProcessDocuments extends Command
{
    protected $signature = 'educa:documents';

    protected $description = 'Completar extracciones pendientes de libros e imágenes en MinerU';

    public function handle(ProcessPendingDocuments $process): int
    {
        $process->execute();

        return self::SUCCESS;
    }
}
