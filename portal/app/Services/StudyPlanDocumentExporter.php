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
     * Genera un archivo Word (.docx) estructurado en formato vertical limpio ("texto para abajo"),
     * fácil de leer y usar directamente en clase sin columnas estrechas.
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
            $body[] = $this->paragraph($this->xml($subtitle), size: 20, color: '475569', spaceAfter: 80);
        }

        // Datos informativos en líneas limpias hacia abajo
        $metaLines = array_filter([
            $subject !== '' ? "Asignatura / Tema: {$subject}" : null,
            $duration !== '' ? "Duración estimada: {$duration}" : null,
            $author !== '' ? "Docente: {$author}" : null,
            "Fecha: {$dateLabel}",
            $includeAnswers ? 'Versión: CLAVE DOCENTE (CON RESPUESTAS)' : null,
        ]);
        foreach ($metaLines as $line) {
            $body[] = $this->paragraph($this->xml($line), bold: true, size: 19, color: $includeAnswers ? 'B45309' : '334155', spaceAfter: 40);
        }

        if (! $includeAnswers && in_array($kind, ['exam', 'worksheet'], true)) {
            $body[] = $this->paragraph('Estudiante: _________________________________________________    Fecha: ___________________', size: 20, spaceBefore: 100, spaceAfter: 60);
            $body[] = $this->paragraph('Curso / Paralelo: ___________________________    Calificación: _________ / 10', size: 20, spaceAfter: 120);
        }

        if ($instructions !== '') {
            $label = $kind === 'study_plan_doc' ? 'Objetivo general y enfoque' : 'Indicaciones generales';
            $body[] = $this->paragraph($this->xml($label), bold: true, size: 23, color: '0F766E', spaceBefore: 160, spaceAfter: 40);
            foreach ($this->splitLines($instructions) as $line) {
                $body[] = $this->paragraph($this->xml($line), size: 20, color: '1E293B', spaceAfter: 60);
            }
        }

        // Desarrollo vertical de las fases ERCA / bloques del plan
        $tableRows = is_array($document['table_rows'] ?? null) ? $document['table_rows'] : [];
        if ($tableRows !== []) {
            $body[] = $this->paragraph(
                $this->xml($kind === 'study_plan_doc' ? 'Desarrollo Metodológico ERCA' : 'Desarrollo de Contenidos y Actividades'),
                bold: true,
                size: 26,
                color: '0F172A',
                spaceBefore: 180,
                spaceAfter: 80,
            );

            foreach ($tableRows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $phaseLabel = trim((string) ($row['phase_or_label'] ?? ''));
                $objective = trim((string) ($row['objective'] ?? ''));
                $explanation = trim((string) ($row['content_and_explanation'] ?? ''));
                $resources = trim((string) ($row['resources_and_assessment'] ?? ''));

                if ($phaseLabel !== '') {
                    $body[] = $this->paragraph($this->xml($phaseLabel), bold: true, size: 24, color: '0F766E', spaceBefore: 160, spaceAfter: 60);
                }
                if ($objective !== '') {
                    $body[] = $this->labeledBlock('Objetivo:', $objective);
                }
                if ($explanation !== '') {
                    foreach ($this->splitLines($explanation) as $line) {
                        $body[] = $this->styledLine($line);
                    }
                }
                if ($resources !== '') {
                    foreach ($this->splitLines($resources) as $line) {
                        $body[] = $this->styledLine($line);
                    }
                }
            }
        }

        // Secciones complementarias (actividades, preguntas, lectura, clave docente) en flujo vertical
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
                foreach ($this->splitLines($secBody) as $line) {
                    $body[] = $this->paragraph($this->xml($line), size: 20, spaceAfter: 80);
                }
            }

            $items = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $sec['items'] ?? [])));
            foreach ($items as $idx => $item) {
                $prefix = preg_match('/^\d+[.)]\s/u', $item) ? '' : ($idx + 1).'. ';
                $body[] = $this->paragraph($this->xml($prefix.$item), size: 20, indentLeft: 200, spaceBefore: 50, spaceAfter: 60);
                if (! $includeAnswers && in_array($kind, ['exam', 'worksheet'], true)) {
                    $body[] = $this->paragraph('____________________________________________________________________________________', size: 18, color: '94A3B8', indentLeft: 200, spaceAfter: 80);
                }
            }

            if ($includeAnswers && ! empty($sec['answer_key'])) {
                $body[] = $this->paragraph('Clave de respuestas (Docente)', bold: true, size: 20, color: '065F46', spaceBefore: 100, spaceAfter: 40);
                foreach ($sec['answer_key'] as $ans) {
                    $ansText = trim((string) $ans);
                    if ($ansText !== '') {
                        $body[] = $this->paragraph($this->xml($ansText), size: 19, color: '065F46', indentLeft: 200, spaceAfter: 40);
                    }
                }
            }
        }

        if (filled($document['teacher_notes'] ?? null) && ($includeAnswers || $kind === 'study_plan_doc')) {
            $body[] = $this->paragraph('Evaluación y recomendaciones para el docente', bold: true, size: 22, color: '92400E', spaceBefore: 180, spaceAfter: 60);
            foreach ($this->splitLines((string) $document['teacher_notes']) as $line) {
                $body[] = $this->paragraph($this->xml($line), size: 19, color: '78350F', spaceAfter: 60);
            }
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
     * @return list<string>
     */
    private function splitLines(string $text): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/\R/u', $text) ?: []),
            fn (string $line): bool => $line !== ''
        ));
    }

    private function styledLine(string $line): string
    {
        if (preg_match('/^(Guion docente|Explicación|Explicación docente|Ejemplo resuelto|Actividades|Recursos|Evaluación):\s*(.+)$/iu', $line, $m)) {
            return $this->labeledBlock($m[1].':', $m[2]);
        }

        return $this->paragraph($this->xml($line), size: 20, indentLeft: 120, spaceAfter: 70);
    }

    private function labeledBlock(string $label, string $text): string
    {
        $pPr = '<w:pPr><w:spacing w:before="40" w:after="70"/><w:ind w:left="120"/></w:pPr>';
        $rLabel = '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:color w:val="0F172A"/><w:sz w:val="20"/></w:rPr>'
            .'<w:t xml:space="preserve">'.$this->xml($label).' </w:t></w:r>';
        $rBody = '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:color w:val="1E293B"/><w:sz w:val="20"/></w:rPr>'
            .'<w:t xml:space="preserve">'.$this->xml($text).'</w:t></w:r>';

        return '<w:p>'.$pPr.$rLabel.$rBody.'</w:p>';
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
