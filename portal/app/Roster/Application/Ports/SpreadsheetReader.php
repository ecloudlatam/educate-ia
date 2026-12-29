<?php

namespace App\Roster\Application\Ports;

interface SpreadsheetReader
{
    public function text(string $path): string;
}
