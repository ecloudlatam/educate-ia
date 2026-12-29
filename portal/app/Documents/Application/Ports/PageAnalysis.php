<?php

namespace App\Documents\Application\Ports;

interface PageAnalysis
{
    public function modelName(): string;

    public function interpretBatch(array $items): array;
}
