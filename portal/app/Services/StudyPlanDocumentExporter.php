<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StudyPlanDocumentExporter
{
    public const KIND_LABELS = [
        'exam' => 'Evaluación imprimible',
        'worksheet' => 'Taller / Hoja de actividades',
        'study_guide' => 'Guía de estudio',
        'study_plan_doc' => 'Documento de planificación ERCA',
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
            'kindLabel' => self::KIND_LABELS[(string) ($document['document_kind'] ?? 'exam')] ?? 'Documento pedagógico',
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
     * @param  array<string, mixed>  $document
     * @param  array{institution: string, author?: string, material_id: int, include_answers?: bool}  $meta
     */
    public function renderDocx(array $document, array $meta): string
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('La extensión ZipArchive de PHP es requerida para exportar a Word (.docx).');
        }

        $includeAnswers = (bool) ($meta['include_answers'] ?? false);
        $kind = (string) ($document['document_kind'] ?? 'exam');
        $kindLabel = self::KIND_LABELS[$kind] ?? 'Documento pedagógico';
        $title = $this->xml((string) ($document['title'] ?? $kindLabel));
        $subtitle = trim((string) ($document['subtitle'] ?? ''));
        $subject = trim((string) ($document['subject_area'] ?? ''));
        $duration = trim((string) ($document['estimated_duration'] ?? ''));
        $institution = $this->xml((string) ($meta['institution'] ?? 'Educa IA'));
        $dateLabel = now()->timezone('America/Guayaquil')->format('d/m/Y');

        $body = [];
        $body[] = $this->paragraph($institution.' · '.$this->xml($kindLabel), bold: true, size: 18, color: '0F766E', spaceAfter: 60);
        $body[] = $this->paragraph($title, bold: true, size: 32, color: '0F172A', spaceAfter: 60);

        $metaParts = array_filter([$subject, $duration, "Fecha: {$dateLabel}", $includeAnswers ? 'CLAVE DOCENTE' : null]);
        if ($subtitle !== '') {
            $body[] = $this->paragraph($this->xml($subtitle), size: 20, color: '475569', spaceAfter: 60);
        }
        if ($metaParts !== []) {
            $body[] = $this->paragraph($this->xml(implode('  |  ', $metaParts)), bold: true, size: 18, color: $includeAnswers ? 'B45309' : '334155', spaceAfter: 160);
        }

        if (! $includeAnswers && in_array($kind, ['exam', 'worksheet'], true)) {
            $body[] = $this->paragraph('Nombre completo: ______________________________________________    Fecha: ________________________', size: 20, spaceAfter: 80);
            $body[] = $this->paragraph('Curso / Paralelo: ___________________________    Calificación: _________ / 10', size: 20, spaceAfter: 180);
        }

        $instructions = trim((string) ($document['general_instructions'] ?? ''));
        if ($instructions !== '') {
            $body[] = $this->paragraph('Indicaciones generales: '.$this->xml($instructions), size: 20, color: '334155', spaceAfter: 160);
        }

        foreach (($document['sections'] ?? []) as $sec) {
            if (! is_array($sec)) {
                continue;
            }
            $heading = trim((string) ($sec['heading'] ?? ''));
            if ($heading !== '') {
                $body[] = $this->paragraph($this->xml($heading), bold: true, size: 24, color: '0F766E', spaceBefore: 160, spaceAfter: 60);
            }
            $secInstr = trim((string) ($sec['instructions'] ?? ''));
            if ($secInstr !== '') {
                $body[] = $this->paragraph($this->xml($secInstr), bold: true, size: 19, color: '334155', spaceAfter: 60);
            }
            $secBody = trim((string) ($sec['body'] ?? ''));
            if ($secBody !== '') {
                $body[] = $this->paragraph($this->xml($secBody), size: 20, spaceAfter: 100);
            }
            foreach (($sec['items'] ?? []) as $item) {
                $text = trim((string) $item);
                if ($text === '') {
                    continue;
                }
                $body[] = $this->paragraph($this->xml($text), size: 20, indentLeft: 240, spaceBefore: 60, spaceAfter: 80);
                if (! $includeAnswers && in_array($kind, ['exam', 'worksheet'], true)) {
                    $body[] = $this->paragraph('____________________________________________________________________________________', size: 18, color: '94A3B8', indentLeft: 240, spaceAfter: 80);
                }
            }
            if ($includeAnswers && ! empty($sec['answer_key'])) {
                $body[] = $this->paragraph('Clave de respuestas:', bold: true, size: 19, color: '065F46', spaceBefore: 80, spaceAfter: 40);
                foreach ($sec['answer_key'] as $ans) {
                    $ansText = trim((string) $ans);
                    if ($ansText !== '') {
                        $body[] = $this->paragraph($this->xml($ansText), size: 19, color: '065F46', indentLeft: 240, spaceAfter: 40);
                    }
                }
            }
        }

        if ($includeAnswers && filled($document['teacher_notes'] ?? null)) {
            $body[] = $this->paragraph('Notas para el docente', bold: true, size: 22, color: '92400E', spaceBefore: 180, spaceAfter: 60);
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
