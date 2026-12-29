<?php

namespace App\Services;

use App\Models\StudentGroup;
use App\Roster\Application\ImportStudents;
use App\Roster\Domain\StudentRoster;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final readonly class StudentRosterImporter
{
    public function __construct(private ImportStudents $import) {}

    public function parseText(string $raw): array
    {
        return StudentRoster::parseText($raw);
    }

    public function parseFile(TemporaryUploadedFile $file, ?int $institutionId = null, ?int $groupId = null, ?int $userId = null): array
    {

        return $this->import->parse(mb_strtolower($file->getClientOriginalExtension()), (string) $file->getMimeType(),
            $file->getClientOriginalName(), fn () => (string) $file->get(), fn () => (string) $file->getRealPath(),
            $institutionId, $groupId, $userId);
    }

    public function syncEntries(StudentGroup $group, array $entries): array
    {
        return $this->import->sync($group->id, $entries);
    }
}
