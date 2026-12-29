<?php

namespace App\Services;

use App\Teaching\Application\Ports\QuestionnaireWord;

class QuestionnaireDocxExporter implements QuestionnaireWord
{
    /**
     * Genera un archivo Word (.docx) válido en OOXML a partir de los ítems formateados de un cuestionario.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array{title: string, institution: string, group?: ?string, include_answers?: bool, subtitle?: ?string}  $meta
     */
    public function render(array $items, array $meta): string
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('La extensión ZipArchive de PHP es requerida para exportar a Word (.docx).');
        }

        $includeAnswers = (bool) ($meta['include_answers'] ?? false);
        $title = $this->xml((string) ($meta['title'] ?? 'Evaluación'));
        $institution = $this->xml((string) ($meta['institution'] ?? 'Educa IA'));
        $group = filled($meta['group'] ?? null) ? ' · '.$this->xml((string) $meta['group']) : '';
        $dateLabel = now()->timezone('America/Guayaquil')->format('d/m/Y');
        $modeLabel = $includeAnswers ? 'CLAVE DOCENTE (CON RESPUESTAS)' : 'EVALUACIÓN IMPRIMIBLE (ESTUDIANTE)';

        $body = [];
        $body[] = $this->paragraph("{$institution}{$group}", bold: true, size: 18, color: '0F766E', spaceAfter: 60);
        $body[] = $this->paragraph($title, bold: true, size: 32, color: '0F172A', spaceAfter: 80);
        $body[] = $this->paragraph("{$modeLabel}  |  Fecha: {$dateLabel}  |  Total de preguntas: ".count($items), bold: true, size: 18, color: $includeAnswers ? 'B45309' : '334155', spaceAfter: 180);

        if (! $includeAnswers) {
            $body[] = $this->paragraph('Nombre completo: ______________________________________________    Cédula / ID: ________________________', size: 20, spaceAfter: 80);
            $body[] = $this->paragraph('Curso / Paralelo: ___________________________    Calificación: _________ / 100', size: 20, spaceAfter: 200);
        }

        foreach ($items as $item) {
            $num = (int) ($item['number'] ?? 1);
            $typeLabel = $this->xml((string) ($item['type_label'] ?? 'Pregunta'));
            $stem = $this->xml((string) ($item['stem'] ?? ''));
            $type = (string) ($item['type'] ?? 'open_ended');

            $body[] = $this->paragraph("{$num}. [{$typeLabel}] {$stem}", bold: true, size: 22, color: '0F172A', spaceBefore: 140, spaceAfter: 80);

            if ($type === 'multiple_choice' && ! empty($item['choices'])) {
                foreach ($item['choices'] as $choice) {
                    $letter = $this->xml((string) ($choice['letter'] ?? ''));
                    $text = $this->xml((string) ($choice['text'] ?? ''));
                    $body[] = $this->paragraph("(   )  {$letter}) {$text}", size: 20, indentLeft: 360, spaceAfter: 40);
                }
            } elseif ($type === 'true_false') {
                $body[] = $this->paragraph('[   ] Verdadero        [   ] Falso', bold: true, size: 20, indentLeft: 360, spaceAfter: 60);
                if (! $includeAnswers) {
                    $body[] = $this->paragraph('Justificación: __________________________________________________________________________', size: 19, indentLeft: 360, spaceAfter: 80);
                }
            } elseif ($type === 'matching') {
                $left = is_array($item['left'] ?? null) ? $item['left'] : [];
                $right = is_array($item['right'] ?? null) ? $item['right'] : [];
                if ($left !== []) {
                    $body[] = $this->paragraph('Columna A:', bold: true, size: 19, indentLeft: 360, spaceAfter: 30);
                    foreach ($left as $entry) {
                        $body[] = $this->paragraph($this->xml(($entry['key'] ?? '').'. '.($entry['text'] ?? '')), size: 19, indentLeft: 520, spaceAfter: 30);
                    }
                }
                if ($right !== []) {
                    $body[] = $this->paragraph('Columna B:', bold: true, size: 19, indentLeft: 360, spaceBefore: 50, spaceAfter: 30);
                    foreach ($right as $entry) {
                        $body[] = $this->paragraph($this->xml(($entry['key'] ?? '').') '.($entry['text'] ?? '')), size: 19, indentLeft: 520, spaceAfter: 30);
                    }
                }
                if (! $includeAnswers && $left !== []) {
                    $blanks = implode('      ', array_map(fn ($e) => ($e['key'] ?? '').' → _____', $left));
                    $body[] = $this->paragraph('Relación correcta:   '.$this->xml($blanks), bold: true, size: 19, indentLeft: 360, spaceBefore: 60, spaceAfter: 80);
                }
            } elseif ($type === 'sequence' && ! empty($item['steps'])) {
                foreach ($item['steps'] as $step) {
                    $body[] = $this->paragraph($this->xml('['.($step['key'] ?? '').'] '.($step['text'] ?? '')), size: 20, indentLeft: 360, spaceAfter: 40);
                }
                if (! $includeAnswers) {
                    $body[] = $this->paragraph('Orden correcto:  ______  →  ______  →  ______  →  ______', bold: true, size: 19, indentLeft: 360, spaceBefore: 50, spaceAfter: 80);
                }
            } elseif (! $includeAnswers) {
                $body[] = $this->paragraph('Respuesta: ______________________________________________________________________________', size: 19, indentLeft: 360, spaceAfter: 60);
                if ($type === 'open_ended') {
                    $body[] = $this->paragraph('__________________________________________________________________________________________', size: 19, indentLeft: 360, spaceAfter: 80);
                }
            }

            if ($includeAnswers && filled($item['answer'] ?? null)) {
                $ans = $this->xml((string) $item['answer']);
                $page = ! empty($item['page_ref']) ? ' (pág. '.(int) $item['page_ref'].')' : '';
                $body[] = $this->paragraph("Respuesta esperada: {$ans}{$page}", bold: true, size: 19, color: '0F766E', indentLeft: 360, spaceBefore: 40, spaceAfter: 100);
            }
        }

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body>'.implode('', $body)
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134"/></w:sectPr>'
            .'</w:body></w:document>';

        $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>';

        $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';

        $tmp = tempnam(sys_get_temp_dir(), 'educa_docx_');
        if ($tmp === false) {
            throw new \RuntimeException('No se pudo crear archivo temporal para Word (.docx).');
        }

        $zip = new \ZipArchive;
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new \RuntimeException('No se pudo empaquetar el archivo Word (.docx).');
        }

        $zip->addFromString('[Content_Types].xml', $contentTypesXml);
        $zip->addFromString('_rels/.rels', $relsXml);
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->close();

        $binary = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $binary;
    }

    private function paragraph(
        string $escapedText,
        bool $bold = false,
        int $size = 20,
        string $color = '1E293B',
        int $indentLeft = 0,
        int $spaceBefore = 0,
        int $spaceAfter = 60,
    ): string {
        $pPr = '<w:pPr><w:spacing w:before="'.$spaceBefore.'" w:after="'.$spaceAfter.'"/>';
        if ($indentLeft > 0) {
            $pPr .= '<w:ind w:left="'.$indentLeft.'"/>';
        }
        $pPr .= '</w:pPr>';

        $rPr = '<w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/>'
            .($bold ? '<w:b/>' : '')
            .'<w:color w:val="'.$color.'"/>'
            .'<w:sz w:val="'.$size.'"/></w:rPr>';

        return '<w:p>'.$pPr.'<w:r>'.$rPr.'<w:t xml:space="preserve">'.$escapedText.'</w:t></w:r></w:p>';
    }

    private function xml(string $text): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? $text;

        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
