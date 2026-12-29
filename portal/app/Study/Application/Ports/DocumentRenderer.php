<?php

namespace App\Study\Application\Ports;

interface DocumentRenderer
{
    public function renderPdf(array $document, array $meta): string;

    public function renderDocx(array $document, array $meta): string;
}
