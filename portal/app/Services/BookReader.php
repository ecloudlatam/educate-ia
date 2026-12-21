<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BookReader
{
    public function read(int $id, string $query, ?int $page, int $offset): array
    {
        $rows = DB::table('book_page_analyses')->where('material_id', $id)
            ->where('active', true)->orderBy('page_number');
        $pages = (clone $rows)->pluck('page_number')->map(fn ($n) => (int) $n)->all();
        abort_if(!$pages, 404);
        $sections = DB::table('book_sections')->where('material_id', $id)->orderBy('position')->get();
        $hits = [];
        $total = 0;
        $needle = Str::lower($query);
        if ($query !== '') {
            foreach ((clone $rows)->cursor() as $row) {
                $analysis = json_decode($row->analysis, true, 512, JSON_THROW_ON_ERROR);
                foreach ($this->segments($row->markdown, $analysis) as $part) {
                    if ($part['action'] === 'skip') {
                        continue;
                    }
                    $source = implode(' ', [$part['title'], $part['topic'], $part['kind'], $part['text']]);
                    $at = mb_strpos(Str::lower($source), $needle);
                    if ($at === false) {
                        continue;
                    }
                    $total++;
                    if ($total > $offset && count($hits) < 12) {
                        $hits[] = ['page' => (int) $row->page_number, 'line' => $part['start'],
                            'printed' => $this->printed($analysis),
                            'excerpt' => mb_substr($source, max(0, $at-45), mb_strlen($query)+100)];
                    }
                    break;
                }
            }
        }

        $page ??= $hits[0]['page'] ?? (int) ($sections->first()?->page_start ?? $pages[0]);
        $position = array_search($page, $pages, true);
        abort_if($position === false, 404);
        $current = $rows->where('page_number', $page)->firstOrFail();
        $analysis = json_decode($current->analysis, true, 512, JSON_THROW_ON_ERROR);
        $path = DB::table('book_chunks')->where('material_id', $id)->where('page_number', $page)
            ->orderBy('position')->pluck('heading_path')->filter()->unique()->implode(' · ');

        return compact('page', 'sections', 'hits', 'total', 'query', 'offset', 'path') + [
            'previous' => $pages[$position-1] ?? null, 'next' => $pages[$position+1] ?? null,
            'printed' => $this->printed($analysis),
            'segments' => $this->segments($current->markdown, $analysis),
        ];
    }

    private function printed(array $analysis): ?string
    {
        $footer = trim($analysis['footer'] ?? '');

        return preg_match('/^[1-9][0-9]{0,4}$/D', $footer) ? $footer : null;
    }

    private function segments(string $markdown, array $analysis): array
    {
        $lines = preg_split('/\R/u', $markdown);
        $parts = $analysis['segments'];
        foreach ($parts as $i => $part) {
            $end = $parts[$i+1]['start'] ?? count($lines)+1;
            $raw = implode("\n", array_slice($lines, $part['start']-1, $end-$part['start']));
            $parts[$i]['text'] = $this->cleanText($raw);
            $parts[$i]['title'] = $this->cleanText((string) ($part['title'] ?? ''));
            $parts[$i]['topic'] = $this->cleanText((string) ($part['topic'] ?? ''));
        }

        return $parts;
    }

    private function cleanText(string $text): string
    {
        $text = preg_replace('/\*{2,3}(.+?)\*{2,3}/u', '$1', $text) ?? $text;
        $text = preg_replace('/(?<![\p{L}\p{N}*])\*(?!\s)([^\n*]+?)(?<!\s)\*(?![\p{L}\p{N}*])/u', '$1', $text) ?? $text;
        $text = preg_replace('/^([ \t]*)\*[ \t]+/mu', '$1• ', $text) ?? $text;
        $text = preg_replace('/\*{2,}/u', '', $text) ?? $text;

        return $text;
    }
}
