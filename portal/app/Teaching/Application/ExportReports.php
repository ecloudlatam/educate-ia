<?php

namespace App\Teaching\Application;

use App\Proctoring\Application\TrackIncidents;

final readonly class ExportReports
{
    public function __construct(private ManageTeaching $teaching, private Ports\ReportStore $reports, private Ports\ReportPdf $pdf, private TrackIncidents $tracker) {}

    public function attempt(object $user, int $id): ?array
    {
        $data = $this->teaching->review($user, $id);
        if (! $data) {
            return null;
        }
        $data['maxStrikes'] = $this->tracker->maxStrikes();

        return ['attempt' => $data['attempt'], 'binary' => $this->pdf->render('attempt-pdf', $data)];
    }

    public function consolidated(object $user, array $filters): array
    {
        $data = $this->reports->report($user, $filters);
        $meta = array_intersect_key($data, array_flip(['selectedGroup', 'selectedExam', 'month', 'cedula']));
        $data['filters'] = array_intersect_key($data, array_flip(['cedula', 'month', 'status']));
        $data['maxStrikes'] = $this->tracker->maxStrikes();

        return [...$meta, 'binary' => $this->pdf->render('consolidated-pdf', $data, true)];
    }
}
