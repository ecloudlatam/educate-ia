<?php

namespace App\Documents\Application\Ports;

interface UploadQueue
{
    public function dispatch(object $record, array $staged): void;
}
