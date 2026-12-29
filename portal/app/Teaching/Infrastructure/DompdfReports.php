<?php

namespace App\Teaching\Infrastructure;

use App\Teaching\Application\Ports\ReportPdf;
use Dompdf\Dompdf;
use Dompdf\Options;

final class DompdfReports implements ReportPdf
{
    public function render(string $template, array $data, bool $landscape = false): string
    {
        $data['generatedAt'] = now()->timezone('America/Guayaquil');
        $html = view('reports.'.$template, $data)->render();
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', $landscape ? 'landscape' : 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }
}
