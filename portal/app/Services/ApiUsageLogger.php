<?php

namespace App\Services;

use App\Usage\Application\RecordUsage;
use App\Usage\Domain\Pricing;

class ApiUsageLogger extends RecordUsage
{
    public static function llamaCreditsPerPage(string $tier): int
    {
        return Pricing::llamaCreditsPerPage($tier);
    }
}
