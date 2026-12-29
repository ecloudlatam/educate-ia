<?php

namespace App\Documents\Infrastructure;

use App\Documents\Application\Ports\ReadingStore;
use App\Services\Practices;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class SqlReadingStore implements ReadingStore
{
    public function book(int $id): ?object
    {
        $scope = DB::table('materials')->where('id', $id)->where('kind', 'questions');
        Practices::applyScope($scope, auth()->user(), 'materials');

        return $scope->first(['id', 'title']);
    }

    private function active(int $id): Builder
    {
        return DB::table('book_page_analyses')->where('material_id', $id)
            ->where('active', true)->orderBy('page_number');
    }

    public function pages(int $id): array
    {
        return $this->active($id)->pluck('page_number')->map(fn ($n) => (int) $n)->all();
    }

    public function sections(int $id): array
    {
        return DB::table('book_sections')->where('material_id', $id)->orderBy('position')->get()->all();
    }

    public function rows(int $id): iterable
    {
        return $this->active($id)->cursor();
    }

    public function page(int $id, int $number): ?object
    {
        return $this->active($id)->where('page_number', $number)->first();
    }

    public function path(int $id, int $page): string
    {
        return DB::table('book_chunks')->where('material_id', $id)->where('page_number', $page)
            ->orderBy('position')->pluck('heading_path')->filter()->unique()->implode(' · ');
    }

    public function image(int $id): ?array
    {
        $query = DB::table('book_images')->join('materials', 'materials.id', '=', 'book_images.material_id')
            ->where('book_images.id', $id);
        Practices::applyScope($query, auth()->user(), 'materials');
        $record = $query->first(['book_images.*']);
        if (! $record || ! Storage::disk('local')->exists($record->storage_path)) {
            return null;
        }

        return ['bytes' => Storage::disk('local')->get($record->storage_path), 'mime' => $record->mime_type ?: 'image/png'];
    }

    public function images(int $id): array
    {
        $map = [];
        foreach (DB::table('book_images')->where('material_id', $id)->get(['id', 'filename']) as $image) {
            $base = strtolower(basename((string) $image->filename));
            if ($base !== '') {
                $map[$base] = route('library.image', ['image' => (int) $image->id], false);
            }
        }

        return $map;
    }
}
