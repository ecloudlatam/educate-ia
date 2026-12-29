<?php

namespace App\Roster\Application;

use App\Roster\Application\Ports\PdfReader;
use App\Roster\Application\Ports\RosterStore;
use App\Roster\Application\Ports\SpreadsheetReader;
use App\Roster\Domain\StudentRoster;

final readonly class ImportStudents
{
    public function __construct(private PdfReader $pdf, private SpreadsheetReader $sheet, private RosterStore $store) {}

    public function parse(string $extension, string $mime, string $name, \Closure $contents, \Closure $path,
        ?int $institutionId, ?int $groupId, ?int $userId): array
    {
        if (in_array($extension, ['csv', 'txt'], true) || str_starts_with($mime, 'text/')) {
            return StudentRoster::parseText($contents());
        }
        if ($extension === 'xlsx' || $mime === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet') {
            return StudentRoster::parseText($this->sheet->text($path()));
        }
        if ($extension === 'pdf' || $mime === 'application/pdf') {
            return StudentRoster::fromPdf($this->pdf->students($contents(), $name, $institutionId, $groupId, $userId));
        }

        return StudentRoster::parseText($contents());
    }

    public function sync(int $groupId, array $entries): array
    {
        return $this->store->sync($groupId, StudentRoster::forSync($entries));
    }
}
