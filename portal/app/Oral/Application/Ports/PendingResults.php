<?php

namespace App\Oral\Application\Ports;

interface PendingResults
{
    public function attempts(): iterable;
}
