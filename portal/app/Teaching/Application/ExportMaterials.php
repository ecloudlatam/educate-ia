<?php

namespace App\Teaching\Application;

use App\Questions\Application\FormatQuestions;
use App\Study\Application\ExportStudyDocument;

final readonly class ExportMaterials
{
    public function __construct(private Ports\ReportStore $reports, private FormatQuestions $formatter, private Ports\ReportPdf $pdf, private Ports\QuestionnaireWord $word, private ExportStudyDocument $study) {}

    public function questionnaire(object $user, int $material, bool $includeAnswers, bool $pdf): ?array
    {
        $record = $this->reports->printable($user, $material);
        if (! $record) {
            return null;
        }
        $items = $this->formatter->items($record, $pdf);
        $binary = $pdf ? $this->pdf->render('questionnaire-pdf', ['material' => $record, 'items' => $items, 'includeAnswers' => $includeAnswers]) : $this->word->render($items, [
            'title' => (string) $record->title,
            'institution' => (string) $record->institution_name,
            'group' => $record->group_name ? (string) $record->group_name : null,
            'include_answers' => $includeAnswers,
        ]);

        return ['title' => $record->title, 'binary' => $binary];
    }

    public function plan(object $user, int $plan, int $message, bool $includeAnswers, bool $pdf): ?array
    {
        $source = $this->reports->study($user, $plan, $message);
        if (! $source) {
            return null;
        }
        [$studyPlan,$document,$institution] = $source;
        $meta = ['institution' => $institution, 'author' => (string) $user->name, 'material_id' => (int) $studyPlan->material_id, 'include_answers' => $includeAnswers];

        return ['title' => $document['title'] ?? $studyPlan->title, 'binary' => $pdf ? $this->study->renderPdf($document, $meta) : $this->study->renderDocx($document, $meta)];
    }
}
