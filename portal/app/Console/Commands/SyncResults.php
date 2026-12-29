<?php

namespace App\Console\Commands;

use App\Oral\Application\SyncPendingResults;
use Illuminate\Console\Command;

final class SyncResults extends Command
{
    protected $signature = 'educa:results';

    protected $description = 'Importar transcripciones y sugerencias de las llamadas finalizadas';

    public function handle(SyncPendingResults $sync): int
    {
        $sync->execute();

        return self::SUCCESS;
    }
}
