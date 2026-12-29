<?php

namespace App\Documents\Application;

use App\Documents\Application\Ports\PageRenderer;
use App\Documents\Application\Ports\ReadingStore;

final readonly class ReadDocument
{
    public function __construct(private ReadingStore $store, private PageRenderer $renderer) {}

    public function execute(int $id, string $query, ?int $page, int $offset): ?array
    {
        $book = $this->store->book($id);
        if (! $book || ! ($pages = $this->store->pages($id))) {
            return null;
        }
        $sections = $this->store->sections($id);
        $hits = [];
        $total = 0;
        $needle = mb_strtolower($query);
        if ($query !== '') {
            foreach ($this->store->rows($id) as $row) {
                $analysis = json_decode($row->analysis, true, 512, JSON_THROW_ON_ERROR);
                foreach ($this->renderer->segments($row->markdown, $analysis) as $part) {
                    if ($part['action'] === 'skip') {
                        continue;
                    }
                    $source = implode(' ', [$part['title'], $part['topic'], $part['kind'], $part['text']]);
                    $at = mb_strpos(mb_strtolower($source), $needle);
                    if ($at === false) {
                        continue;
                    }
                    $total++;
                    if ($total > $offset && count($hits) < 12) {
                        $hits[] = ['page' => (int) $row->page_number, 'line' => $part['start'],
                            'printed' => $this->printed($analysis),
                            'excerpt' => mb_substr($source, max(0, $at - 45), mb_strlen($query) + 100)];
                    }
                    break;
                }
            }
        }

        $page ??= $hits[0]['page'] ?? (int) ($sections[0]->page_start ?? $pages[0]);
        $position = array_search($page, $pages, true);

        if ($position === false || ! ($current = $this->store->page($id, $page))) {
            return null;
        }
        $analysis = json_decode($current->analysis, true, 512, JSON_THROW_ON_ERROR);
        $path = $this->store->path($id, $page);
        $imageMap = $this->store->images($id);

        return compact('book', 'page', 'sections', 'hits', 'total', 'query', 'offset', 'path') + [
            'previous' => $pages[$position - 1] ?? null, 'next' => $pages[$position + 1] ?? null,
            'printed' => $this->printed($analysis),
            'segments' => $this->renderer->segments($current->markdown, $analysis, renderHtml: true, query: $query, imageMap: $imageMap),
        ];
    }

    private function printed(array $analysis): ?string
    {
        $footer = trim($analysis['footer'] ?? '');

        return preg_match('/^[1-9][0-9]{0,4}$/D', $footer) ? $footer : null;
    }
}
