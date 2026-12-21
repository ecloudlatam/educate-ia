<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class BookIndexer
{
    public function indexPages(int $materialId, array $pages): array
    {
        return app(IngestionClient::class)->request('pages', compact('materialId', 'pages'));
    }

    public function indexPlainText(int $materialId, string $text): array
    {
        return app(IngestionClient::class)->request('text', compact('materialId', 'text'));
    }

    public function reindexFromStoredChunks(int $materialId): array
    {
        return app(IngestionClient::class)->request('reindex', compact('materialId'));
    }

    /**
     * Recupera por SQL (0 tokens) los fragmentos e imágenes de los capítulos o rango de páginas elegidos.
     *
     * @param  list<int>  $sectionIds
     * @return array{
     *     text: string,
     *     chunks: list<object>,
     *     images: list<object>,
     *     sections: list<object>,
     *     page_start: int,
     *     page_end: int,
     *     token_estimate: int
     * }
     */
    public function slice(int $materialId, array $sectionIds = [], ?int $pageStart = null, ?int $pageEnd = null): array
    {
        $selectedSections = collect();
        $cleanIds = array_values(array_filter(array_map('intval', $sectionIds), fn (int $id): bool => $id > 0));

        if ($cleanIds !== []) {
            $selectedSections = DB::table('book_sections')
                ->where('material_id', $materialId)
                ->where(function ($query) use ($cleanIds): void {
                    $query->whereIn('id', $cleanIds)->orWhereIn('parent_id', $cleanIds);
                })
                ->orderBy('position')
                ->get();
        }

        $chunksQuery = DB::table('book_chunks')
            ->where('material_id', $materialId)
            ->orderBy('position');

        if ($cleanIds !== []) {
            $chunksQuery->whereIn('section_id', $selectedSections->pluck('id'));
        }
        if ($pageStart !== null) {
            $chunksQuery->where('page_number', '>=', $pageStart);
        }
        if ($pageEnd !== null) {
            $chunksQuery->where('page_number', '<=', $pageEnd);
        }

        $chunks = $chunksQuery->get()->all();
        if ($chunks === []) {
            $fallbackDoc = '';
            if (!$cleanIds && !$pageStart && !$pageEnd && !$this->hasAnalysis($materialId)) {
                $fallbackDoc = (string) DB::table('materials')->where('id', $materialId)->value('document');
            }

            return [
                'text' => $fallbackDoc,
                'chunks' => [],
                'images' => [],
                'sections' => $selectedSections->all(),
                'page_start' => $pageStart ?? 1,
                'page_end' => $pageEnd ?? 1,
                'token_estimate' => max(0, (int) ceil(mb_strlen($fallbackDoc) / 4)),
            ];
        }

        $chunkPages = array_values(array_unique(array_map(fn (object $c): int => (int) $c->page_number, $chunks)));
        $resolvedStart = $pageStart ?? min($chunkPages);
        $resolvedEnd = $pageEnd ?? max($chunkPages);

        $images = DB::table('book_images')
            ->where('material_id', $materialId)
            ->whereIn('page_number', $chunkPages)
            ->orderBy('page_number')
            ->orderBy('id')
            ->get()
            ->all();

        if ($selectedSections->isEmpty()) {
            $selectedSections = DB::table('book_sections')
                ->where('material_id', $materialId)
                ->where('page_end', '>=', $resolvedStart)
                ->where('page_start', '<=', $resolvedEnd)
                ->orderBy('position')
                ->get()
                ->values();
        }

        $formattedBlocks = [];
        $tokenSum = 0;
        foreach ($chunks as $chunk) {
            $header = $chunk->heading_path ? " [{$chunk->heading_path}]" : '';
            $formattedBlocks[] = "[Página {$chunk->page_number}{$header}]\n{$chunk->content}";
            $tokenSum += (int) $chunk->token_estimate;
        }

        return [
            'text' => implode("\n\n", $formattedBlocks),
            'chunks' => $chunks,
            'images' => $images,
            'sections' => $selectedSections->all(),
            'page_start' => $resolvedStart,
            'page_end' => $resolvedEnd,
            'token_estimate' => $tokenSum,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function sectionOptions(int $materialId): array
    {
        $options = [];
        foreach (DB::table('book_sections')->where('material_id', $materialId)->orderBy('position')->get() as $row) {
            $prefix = $row->parent_id ? '↳ ' : '';
            $pages = $row->page_start === $row->page_end
                ? "pág. {$row->page_start}"
                : "págs. {$row->page_start}–{$row->page_end}";
            $options[(int) $row->id] = "{$prefix}{$row->title} ({$pages} · ~{$row->token_estimate} tok)";
        }

        return $options;
    }

    public function hasAnalysis(int $materialId): bool
    {
        return DB::table('book_page_analyses')->where('material_id', $materialId)->where('active', true)->exists();
    }
}
