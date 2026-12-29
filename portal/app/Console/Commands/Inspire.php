<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;

final class Inspire extends Command
{
    protected $signature = 'inspire';

    protected $description = 'Display an inspiring quote';

    public function handle(): int
    {
        $this->comment(Inspiring::quote());

        return self::SUCCESS;
    }
}
