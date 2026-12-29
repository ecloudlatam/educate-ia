<?php

namespace App\Study\Infrastructure;

use App\Study\Application\Ports\StudyImages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class LocalStudyImages implements StudyImages
{
    public function embedded(array $imageIds, int $materialId): array
    {
        $imagesById = [];
        if ($imageIds !== [] && $materialId > 0) {
            $rows = DB::table('book_images')
                ->where('material_id', $materialId)
                ->whereIn('id', array_values(array_unique($imageIds)))
                ->get(['id', 'storage_path', 'mime_type', 'caption']);

            foreach ($rows as $row) {
                if (! Storage::disk('local')->exists((string) $row->storage_path)) {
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

        return $imagesById;
    }
}
