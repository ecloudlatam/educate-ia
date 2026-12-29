<?php

namespace App\Study\Application;

class ExportStudyDocument
{
    public const KIND_LABELS = [
        'exam' => 'Evaluación en Word',
        'worksheet' => 'Taller / Hoja de actividades',
        'study_guide' => 'Guía de estudio',
        'study_plan_doc' => 'Plan de estudio ERCA',
    ];

    public function __construct(private Ports\StudyImages $images, private Ports\DocumentRenderer $renderer) {}

    public function renderPdf(array $document, array $meta): string
    {
        $document['sections'] = $this->hydrateSectionsWithImages($document['sections'] ?? [], (int) $meta['material_id']);

        return $this->renderer->renderPdf($document, $meta);
    }

    public function renderDocx(array $document, array $meta): string
    {
        return $this->renderer->renderDocx($document, $meta);
    }

    /**
     * @param  array<int, mixed>  $sections
     * @return list<array<string, mixed>>
     */
    private function hydrateSectionsWithImages(array $sections, int $materialId): array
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

        $imagesById = $this->images->embedded($imageIds, $materialId);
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
}
