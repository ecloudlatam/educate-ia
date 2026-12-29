<?php

namespace App\Teaching\Application\Ports;

interface ReportPdf
{
    public function render(string $template, array $data, bool $landscape = false): string;
}
