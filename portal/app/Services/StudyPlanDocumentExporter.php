<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StudyPlanDocumentExporter
{
    public const KIND_LABELS = [
        'exam' => 'Evaluación en Word',
        'worksheet' => 'Taller / Hoja de actividades',
        'study_guide' => 'Guía de estudio',
        'study_plan_doc' => 'Plan de estudio ERCA',
    ];

    /**
     * @param  array<string, mixed>  $document
     * @param  array{institution: string, author?: string, material_id: int, include_answers?: bool}  $meta
     */
    public function renderPdf(array $document, array $meta): string
    {
        $includeAnswers = (bool) ($meta['include_answers'] ?? false);
        $sections = $this->hydrateSectionsWithImages($document['sections'] ?? [], (int) $meta['material_id'], embedDataUri: true);

        $html = view('reports.study-plan-document-pdf', [
            'document' => $document,
            'kindLabel' => self::KIND_LABELS[(string) ($document['document_kind'] ?? 'study_plan_doc')] ?? 'Documento pedagógico',
            'sections' => $sections,
            'institution' => (string) ($meta['institution'] ?? 'Educa IA'),
            'author' => (string) ($meta['author'] ?? ''),
            'includeAnswers' => $includeAnswers,
            'generatedAt' => now()->timezone('America/Guayaquil'),
        ])->render();

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * Genera un archivo Word (.docx) estructurado con tablas/cuadrículas OOXML reales (ficha informativa + matriz ERCA + secciones).
     *
     * @param  array<string, mixed>  $document
     * @param  array{institution: string, author?: string, material_id: int, include_answers?: bool}  $meta
     */
    public function renderDocx(array $document, array $meta): string
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('La extensión ZipArchive de PHP es requerida para exportar a Word (.docx).');
        }

        $includeAnswers = (bool) ($meta['include_answers'] ?? false);
        $kind = (string) ($document['document_kind'] ?? 'study_plan_doc');
        $kindLabel = self::KIND_LABELS[$kind] ?? 'Documento pedagógico';
        $title = trim((string) ($document['title'] ?? $kindLabel));
        $subtitle = trim((string) ($document['subtitle'] ?? ''));
        $subject = trim((string) ($document['subject_area'] ?? ''));
        $duration = trim((string) ($document['estimated_duration'] ?? ''));
        $institution = trim((string) ($meta['institution'] ?? 'Educa IA'));
        $author = trim((string) ($meta['author'] ?? ''));
        $dateLabel = now()->timezone('America/Guayaquil')->format('d/m/Y');
        $instructions = trim((string) ($document['general_instructions'] ?? ''));

        $body = [];
        $body[] = $this->paragraph($this->xml(mb_strtoupper($institution).' · '.mb_strtoupper($kindLabel)), bold: true, size: 17, color: '0F766E', spaceAfter: 40);
        $body[] = $this->paragraph($this->xml($title), bold: true, size: 32, color: '0F172A', spaceAfter: 60);
        if ($subtitle !== '') {
            $body[] = $this->paragraph($this->xml($subtitle), size: 20, color: '475569', spaceAfter: 100);
        }

        // 1. Tabla de datos informativos (cuadrícula 2 columnas)
        $infoRows = [
            ['Institución', $institution, 'Fecha', $dateLabel],
            ['Asignatura / Tema', $subject ?: '—', 'Duración estimada', $duration ?: '—'],
            ['Tipo de documento', $kindLabel.($includeAnswers ? ' (Clave docente)' : ''), 'Docente', $author ?: '—'],
        ];
        $body[] = $this->table(
            headers: [],
            rows: $infoRows,
            colWidths: [1900, 3200, 1900, 2638],
            labelCols: [0, 2],
        );

        if (! $includeAnswers && in_array($kind, ['exam', 'worksheet'], true)) {
            $body[] = $this->paragraph('', size: 8, spaceAfter: 40);
            $body[] = $this->table(
                headers: [],
                rows: [
                    ['Estudiante', '___________________________________', 'Fecha', '_______________'],
                    ['Curso / Paralelo', '______________________', 'Calificación', '______ / 10'],
                ],
                colWidths: [1700, 3700, 1500, 2738],
                labelCols: [0, 2],
            );
        }

        if ($instructions !== '') {
            $body[] = $this->paragraph(
                $this->xml(($kind === 'study_plan_doc' ? 'Objetivo general / Enfoque: ' : 'Indicaciones generales: ').$instructions),
                size: 20,
                color: '1E293B',
                spaceBefore: 140,
                spaceAfter: 140,
            );
        }

        // 2. Cuadrícula principal (Matriz ERCA o tabla de planificación)
        $tableRows = is_array($document['table_rows'] ?? null) ? $document['table_rows'] : [];
        if ($tableRows !== []) {
            $body[] = $this->paragraph(
                $this->xml($kind === 'study_plan_doc' ? 'Matriz de Planificación Metodológica ERCA' : 'Cuadrícula de Contenidos y Actividades'),
                bold: true,
                size: 24,
                color: '0F766E',
                spaceBefore: 140,
                spaceAfter: 80,
            );

            $gridRows = [];
            foreach ($tableRows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $gridRows[] = [
                    trim((string) ($row['phase_or_label'] ?? '')),
                    trim((string) ($row['objective'] ?? '')),
                    trim((string) ($row['content_and_explanation'] ?? '')),
                    trim((string) ($row['resources_and_assessment'] ?? '')),
                ];
            }
            if ($gridRows !== []) {
                $body[] = $this->table(
                    headers: ['Fase / Tiempo', 'Objetivo', 'Guion docente y desarrollo en clase', 'Ejemplo resuelto y recursos'],
                    rows: $gridRows,
                    colWidths: [1450, 1950, 3538, 2700],
                    labelCols: [0],
                );
            }
        }

        // 3. Secciones complementarias (actividades, preguntas, lectura, clave docente)
        foreach (($document['sections'] ?? []) as $sec) {
            if (! is_array($sec)) {
                continue;
            }
            $heading = trim((string) ($sec['heading'] ?? ''));
            if ($heading !== '') {
                $body[] = $this->paragraph($this->xml($heading), bold: true, size: 24, color: '0F766E', spaceBefore: 180, spaceAfter: 60);
            }
            $secInstr = trim((string) ($sec['instructions'] ?? ''));
            if ($secInstr !== '') {
                $body[] = $this->paragraph($this->xml($secInstr), bold: true, size: 19, color: '334155', spaceAfter: 60);
            }
            $secBody = trim((string) ($sec['body'] ?? ''));
            if ($secBody !== '') {
                $body[] = $this->paragraph($this->xml($secBody), size: 20, spaceAfter: 100);
            }

            $items = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $sec['items'] ?? [])));
            if ($items !== []) {
                if (in_array($kind, ['exam', 'worksheet'], true)) {
                    foreach ($items as $item) {
                        $body[] = $this->paragraph($this->xml($item), size: 20, indentLeft: 200, spaceBefore: 60, spaceAfter: 60);
                        if (! $includeAnswers) {
                            $body[] = $this->paragraph('____________________________________________________________________________________', size: 18, color: '94A3B8', indentLeft: 200, spaceAfter: 80);
                        }
                    }
                } else {
                    $itemRows = [];
                    foreach ($items as $idx => $item) {
                        $itemRows[] = [(string) ($idx + 1), $item];
                    }
                    $body[] = $this->table(
                        headers: ['#', 'Actividad / Indicador'],
                        rows: $itemRows,
                        colWidths: [700, 8938],
                        labelCols: [0],
                    );
                }
            }

            if ($includeAnswers && ! empty($sec['answer_key'])) {
                $keyRows = [];
                foreach ($sec['answer_key'] as $idx => $ans) {
                    $ansText = trim((string) $ans);
                    if ($ansText !== '') {
                        $keyRows[] = [(string) ($idx + 1), $ansText];
                    }
                }
                if ($keyRows !== []) {
                    $body[] = $this->paragraph('Clave de respuestas (Docente)', bold: true, size: 19, color: '065F46', spaceBefore: 100, spaceAfter: 40);
                    $body[] = $this->table(
                        headers: ['#', 'Respuesta esperada / Criterio'],
                        rows: $keyRows,
                        colWidths: [700, 8938],
                        labelCols: [0],
                        headerFill: '065F46',
                    );
                }
            }
        }

        if (filled($document['teacher_notes'] ?? null) && ($includeAnswers || $kind === 'study_plan_doc')) {
            $body[] = $this->paragraph('Observaciones y evaluación docente', bold: true, size: 22, color: '92400E', spaceBefore: 180, spaceAfter: 60);
            $body[] = $this->paragraph($this->xml((string) $document['teacher_notes']), size: 19, color: '78350F', spaceAfter: 80);
        }

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .implode('', $body)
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

        $tmp = tempnam(sys_get_temp_dir(), 'educa_plan_docx_');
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

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     * @param  list<int>  $colWidths
     * @param  list<int>  $labelCols
     */
    private function table(
        array $headers,
        array $rows,
        array $colWidths,
        array $labelCols = [],
        string $headerFill = '0F766E',
    ): string {
        $totalWidth = array_sum($colWidths);
        $tblPr = '<w:tblPr>'
            .'<w:tblW w:w="'.$totalWidth.'" w:type="dxa"/>'
            .'<w:tblBorders>'
            .'<w:top w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            .'<w:left w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            .'<w:bottom w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            .'<w:right w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            .'<w:insideH w:val="single" w:sz="4" w:space="0" w:color="CBD5E1"/>'
            .'<w:insideV w:val="single" w:sz="4" w:space="0" w:color="CBD5E1"/>'
            .'</w:tblBorders>'
            .'<w:tblCellMar>'
            .'<w:top w:w="100" w:type="dxa"/><w:left w:w="130" w:type="dxa"/>'
            .'<w:bottom w:w="100" w:type="dxa"/><w:right w:w="130" w:type="dxa"/>'
            .'</w:tblCellMar>'
            .'</w:tblPr>';

        $gridCols = implode('', array_map(fn (int $w): string => '<w:gridCol w:w="'.$w.'"/>', $colWidths));
        $xmlRows = [];

        if ($headers !== []) {
            $cells = [];
            foreach ($headers as $idx => $label) {
                $width = $colWidths[$idx] ?? 2000;
                $cells[] = $this->tableCell($label, $width, bold: true, color: 'FFFFFF', fill: $headerFill, size: 19);
            }
            $xmlRows[] = '<w:tr><w:trPr><w:tblHeader/></w:trPr>'.implode('', $cells).'</w:tr>';
        }

        foreach ($rows as $rIdx => $row) {
            $cells = [];
            $rowFill = $rIdx % 2 === 1 ? 'F8FAFC' : 'FFFFFF';
            foreach ($colWidths as $cIdx => $width) {
                $val = (string) ($row[$cIdx] ?? '');
                $isLabel = in_array($cIdx, $labelCols, true);
                $fill = $isLabel && $headers === [] ? 'F1F5F9' : $rowFill;
                $cells[] = $this->tableCell(
                    $val,
                    $width,
                    bold: $isLabel,
                    color: $isLabel ? '0F172A' : '1E293B',
                    fill: $fill,
                    size: 18,
                );
            }
            $xmlRows[] = '<w:tr>'.implode('', $cells).'</w:tr>';
        }

        return '<w:tbl>'.$tblPr.'<w:tblGrid>'.$gridCols.'</w:tblGrid>'.implode('', $xmlRows).'</w:tbl>';
    }

    private function tableCell(
        string $text,
        int $width,
        bool $bold = false,
        string $color = '1E293B',
        string $fill = 'FFFFFF',
        int $size = 18,
    ): string {
        $lines = preg_split('/\R/u', trim($text)) ?: [''];
        $paragraphs = [];
        foreach ($lines as $line) {
            $paragraphs[] = $this->paragraph($this->xml($line), bold: $bold, size: $size, color: $color, spaceAfter: 30);
        }

        return '<w:tc><w:tcPr>'
            .'<w:tcW w:w="'.$width.'" w:type="dxa"/>'
            .'<w:shd w:val="clear" w:color="auto" w:fill="'.$fill.'"/>'
            .'</w:tcPr>'
            .implode('', $paragraphs)
            .'</w:tc>';
    }

    /**
     * @param  array<int, mixed>  $sections
     * @return list<array<string, mixed>>
     */
    private function hydrateSectionsWithImages(array $sections, int $materialId, bool $embedDataUri): array
    {
        $imageIds = [];
        foreach ($sections as $sec) {
            if (! is_array($sec)) {
                continue;
            }
            foreach (($sec['image_ids'] ?? []) as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $imageIds[] = (int) $id;
                }
            }
        }

        $imagesById = [];
        if ($imageIds !== [] && $materialId > 0) {
            $rows = DB::table('book_images')
                ->where('material_id', $materialId)
                ->whereIn('id', array_values(array_unique($imageIds)))
                ->get(['id', 'storage_path', 'mime_type', 'caption']);

            foreach ($rows as $row) {
                if (! $embedDataUri || ! Storage::disk('local')->exists((string) $row->storage_path)) {
                    continue;
                }
                $raw = Storage::disk('local')->get((string) $row->storage_path);
                if (! is_string($raw) || $raw === '') {
                    continue;
                }
                $mime = (string) ($row->mime_type ?: 'image/jpeg');
                $imagesById[(int) $row->id] = [
                    'data_uri' => 'data:'.$mime.';base64,'.base64_encode($raw),
                    'caption' => (string) ($row->caption ?? ''),
                ];
            }
        }

        $result = [];
        foreach ($sections as $sec) {
            if (! is_array($sec)) {
                continue;
            }
            $attached = [];
            foreach (($sec['image_ids'] ?? []) as $id) {
                $intId = (int) $id;
                if (isset($imagesById[$intId])) {
                    $attached[] = $imagesById[$intId];
                }
            }
            $sec['images'] = $attached;
            $result[] = $sec;
        }

        return $result;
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
