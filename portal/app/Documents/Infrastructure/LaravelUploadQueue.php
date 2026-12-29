<?php

namespace App\Documents\Infrastructure;

use App\Documents\Application\Ports\UploadQueue;
use App\Jobs\UploadDocumentToMineru;

final class LaravelUploadQueue implements UploadQueue
{
    public function dispatch(object $record, array $staged): void
    {
        UploadDocumentToMineru::dispatch($record->id, $staged['pending_path'], $staged['original_name'],
            $staged['tier'], $staged['extract_images'], $record->group_id, $record->user_id, $record->institution_id);
    }
}
