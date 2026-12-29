<?php

namespace App\Documents\Infrastructure;

use App\Documents\Application\Ports\DocumentRecords;
use App\Documents\Domain\DocumentUpload;
use App\Services\Practices;
use Illuminate\Support\Facades\DB;

final class SqlDocumentRecords implements DocumentRecords
{
    public function create(string $title, array $attributes): object
    {
        $actor = auth()->user();
        $owner = [
            'group_id' => (new Practices($actor))->resolveGroupId(null),
            'institution_id' => $actor->institution_id,
            'user_id' => $actor->id,
        ];
        $id = DB::table('materials')->insertGetId([
            ...$attributes, ...$owner, 'kind' => 'questions', 'usage_mode' => 'source_document',
            'title' => $title, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return (object) ['id' => (int) $id, ...$owner];
    }

    public function pending(): iterable
    {
        return DB::table('materials')->where('kind', 'questions')
            ->where('parse_job', '!=', DocumentUpload::QUEUED)->lazyById(50);
    }

    public function queued(int $id): ?object
    {
        return DB::table('materials')->where('id', $id)->where('parse_job', DocumentUpload::QUEUED)->first();
    }

    public function update(int $id, string $expectedJob, array $changes): bool
    {
        return DB::table('materials')->where('id', $id)->where('parse_job', $expectedJob)
            ->update([...$changes, 'updated_at' => now()]) === 1;
    }
}
