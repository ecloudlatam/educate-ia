<?php

namespace App\Documents\Infrastructure;

use App\Documents\Application\Ports\IndexStore;
use Illuminate\Support\Facades\DB;

final class SqlIndexStore implements IndexStore
{
    public function cached(int $id, string $revision): array
    {
        return DB::table('book_page_analyses')->where('material_id', $id)
            ->where('revision', $revision)->pluck('analysis', 'page_number')->all();
    }

    public function saveAnalyses(array $rows): void
    {
        DB::table('book_page_analyses')->insert($rows);
    }

    public function publish(int $materialId, string $revision, array $detected, array $chunks, int $maxPage): array
    {
        return DB::transaction(function () use ($materialId, $revision, $detected, $chunks, $maxPage): array {
            DB::table('book_page_analyses')->where('material_id', $materialId)->where('revision', '!=', $revision)->delete();
            DB::table('book_page_analyses')->where('material_id', $materialId)->where('revision', $revision)->update(['active' => true]);
            DB::table('book_chunks')->where('material_id', $materialId)->delete();
            DB::table('book_sections')->where('material_id', $materialId)->delete();

            $sectionIdMap = [];
            $lastLevelOneId = null;
            foreach ($detected as $pos => $sec) {
                $parentId = $sec['level'] > 1 ? $lastLevelOneId : null;
                $id = (int) DB::table('book_sections')->insertGetId([
                    'material_id' => $materialId,
                    'parent_id' => $parentId,
                    'position' => $pos,
                    'level' => $sec['level'],
                    'title' => mb_substr($sec['title'], 0, 250),
                    'page_start' => $sec['page_start'],
                    'page_end' => $sec['page_end'],
                    'char_count' => $sec['char_count'],
                    'token_estimate' => max(1, (int) ceil($sec['char_count'] / 4)),
                ]);
                if ($sec['level'] === 1) {
                    $lastLevelOneId = $id;
                }
                $sectionIdMap[$pos] = $id;
            }

            $imageSections = [];
            foreach ($chunks as $pos => $chunk) {
                $section = $sectionIdMap[$chunk['section_id']] ?? null;
                $imageSections[$chunk['page_number']] ??= $section;
                $chunks[$pos]['section_id'] = $section;
            }
            foreach (array_chunk($chunks, 200) as $batch) {
                DB::table('book_chunks')->insert($batch);
            }

            $images = DB::table('book_images')->where('material_id', $materialId)->get(['id', 'page_number']);
            foreach ($images as $image) {
                $matchedSectionId = $imageSections[(int) $image->page_number] ?? null;
                if ($matchedSectionId !== null) {
                    DB::table('book_images')->where('id', $image->id)->update(['section_id' => $matchedSectionId]);
                }
            }

            DB::table('materials')->where('id', $materialId)->update([
                'page_count' => $maxPage,
                'updated_at' => now(),
            ]);

            return [
                'sections_count' => count($sectionIdMap),
                'chunks_count' => count($chunks),
                'page_count' => $maxPage,
            ];
        });
    }

    public function originals(int $materialId): array
    {
        return DB::table('book_page_analyses')->where('material_id', $materialId)
            ->where('active', true)->orderBy('page_number')->get()->map(fn ($row) => [
                'page' => $row->page_number,
                'markdown' => $row->markdown,
                'header' => json_decode($row->analysis, true)['header'] ?? '',
                'footer' => json_decode($row->analysis, true)['footer'] ?? '',
            ])->all();

    }

    public function chunks(int $materialId): array
    {
        return DB::table('book_chunks')
            ->where('material_id', $materialId)
            ->orderBy('page_number')
            ->orderBy('position')
            ->get(['page_number', 'content'])->all();

    }

    public function plainText(int $materialId): string
    {
        return (string) DB::table('materials')->where('id', $materialId)->value('document');
    }
}
