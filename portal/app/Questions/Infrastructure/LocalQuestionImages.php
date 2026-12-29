<?php

namespace App\Questions\Infrastructure;

use App\Questions\Application\Ports\QuestionImages;
use App\Services\Practices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class LocalQuestionImages implements QuestionImages
{
    /**
     * @param  list<array<string, mixed>>  $imageOptions
     * @return list<array<string, mixed>>
     */
    public function hydrate(array $imageOptions, bool $embedImagesForPdf): array
    {
        $hydrated = [];
        $ids = array_values(array_filter(array_map(fn ($o) => (int) ($o['image_id'] ?? 0), $imageOptions)));
        $actor = auth()->user();
        $records = $ids !== [] && $actor
            ? DB::table('book_images')->whereIn('id', $ids)->whereIn('material_id', Practices::applyScope(DB::table('materials'), $actor, 'materials')->select('id'))->get()->keyBy('id')
            : collect();

        foreach ($imageOptions as $idx => $opt) {
            $id = (int) ($opt['image_id'] ?? 0);
            $rec = $records->get($id);
            $dataUri = null;
            if ($embedImagesForPdf && $rec && Storage::disk('local')->exists($rec->storage_path)) {
                $bytes = Storage::disk('local')->get($rec->storage_path);
                if ($bytes) {
                    $mime = $rec->mime_type ?: 'image/png';
                    $dataUri = 'data:'.$mime.';base64,'.base64_encode($bytes);
                }
            }
            $hydrated[] = [
                'image_id' => $id,
                'slot' => (string) ($opt['slot'] ?? ('IMG_'.($idx + 1))),
                'letter' => chr(65 + $idx),
                'page_number' => (int) ($opt['page_number'] ?? ($rec->page_number ?? 1)),
                'filename' => (string) ($opt['filename'] ?? ($rec->filename ?? 'figura.png')),
                'marked_x' => ! empty($opt['marked_x']),
                'data_uri' => $dataUri,
                'url' => $id > 0 ? route('library.image', ['image' => $id]) : null,
            ];
        }

        return $hydrated;
    }
}
