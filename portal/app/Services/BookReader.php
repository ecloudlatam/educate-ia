<?php

namespace App\Services;

use DOMDocument;
use DOMText;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class BookReader
{
    private ?GithubFlavoredMarkdownConverter $markdown = null;

    private ?HtmlSanitizer $sanitizer = null;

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
        $imageMap = $this->materialImageMap($id);

        return compact('page', 'sections', 'hits', 'total', 'query', 'offset', 'path') + [
            'previous' => $pages[$position-1] ?? null, 'next' => $pages[$position+1] ?? null,
            'printed' => $this->printed($analysis),
            'segments' => $this->segments($current->markdown, $analysis, renderHtml: true, query: $query, imageMap: $imageMap),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function materialImageMap(int $materialId): array
    {
        $map = [];
        foreach (DB::table('book_images')->where('material_id', $materialId)->get(['id', 'filename']) as $image) {
            $base = strtolower(basename((string) $image->filename));
            if ($base !== '') {
                $map[$base] = route('library.image', ['image' => (int) $image->id], false);
            }
        }

        return $map;
    }

    private function printed(array $analysis): ?string
    {
        $footer = trim($analysis['footer'] ?? '');

        return preg_match('/^[1-9][0-9]{0,4}$/D', $footer) ? $footer : null;
    }

    /**
     * @param  array<string, string>  $imageMap
     */
    private function segments(string $markdown, array $analysis, bool $renderHtml = false, string $query = '', array $imageMap = []): array
    {
        $lines = preg_split('/\R/u', $markdown);
        $parts = $analysis['segments'];
        foreach ($parts as $i => $part) {
            $end = $parts[$i+1]['start'] ?? count($lines)+1;
            $raw = implode("\n", array_slice($lines, $part['start']-1, $end-$part['start']));
            $parts[$i]['text'] = $this->plainText($raw);
            $parts[$i]['title'] = $this->plainText((string) ($part['title'] ?? ''));
            $parts[$i]['topic'] = $this->plainText((string) ($part['topic'] ?? ''));
            if ($renderHtml) {
                $parts[$i]['html'] = $this->renderHtml($raw, $part['action'] === 'skip' ? '' : $query, $imageMap);
            }
        }

        return $parts;
    }

    /**
     * @param  array<string, string>  $imageMap
     */
    private function renderHtml(string $markdown, string $query = '', array $imageMap = []): string
    {
        if (trim($markdown) === '') {
            return '';
        }

        if ($imageMap !== []) {
            $markdown = preg_replace_callback(
                '/!\[([^\]]*)\]\(([^)\s]+)\)/u',
                function (array $matches) use ($imageMap): string {
                    $base = strtolower(basename($matches[2]));
                    if (! isset($imageMap[$base])) {
                        return $matches[0];
                    }

                    return '!['.$matches[1].']('.$imageMap[$base].')';
                },
                $markdown,
            ) ?? $markdown;

            $markdown = preg_replace_callback(
                '/(<img\b[^>]*\bsrc=)(["\'])([^"\']+)\2/iu',
                function (array $matches) use ($imageMap): string {
                    $base = strtolower(basename($matches[3]));
                    if (! isset($imageMap[$base])) {
                        return $matches[0];
                    }

                    return $matches[1].$matches[2].$imageMap[$base].$matches[2];
                },
                $markdown,
            ) ?? $markdown;
        }

        $converted = (string) $this->markdownConverter()->convert($markdown)->getContent();
        $sanitized = $this->htmlSanitizer()->sanitize($converted);

        return $this->postProcessHtml($sanitized, $query);
    }

    private function markdownConverter(): GithubFlavoredMarkdownConverter
    {
        return $this->markdown ??= new GithubFlavoredMarkdownConverter([
            'html_input' => 'allow',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]);
    }

    private function htmlSanitizer(): HtmlSanitizer
    {
        if ($this->sanitizer !== null) {
            return $this->sanitizer;
        }

        $config = (new HtmlSanitizerConfig())
            ->withMaxInputLength(500_000)
            ->dropElement('script')
            ->dropElement('style')
            ->allowElement('p')
            ->allowElement('br')
            ->allowElement('hr')
            ->allowElement('blockquote')
            ->allowElement('pre')
            ->allowElement('code')
            ->allowElement('h1')
            ->allowElement('h2')
            ->allowElement('h3')
            ->allowElement('h4')
            ->allowElement('h5')
            ->allowElement('h6')
            ->allowElement('strong')
            ->allowElement('b')
            ->allowElement('em')
            ->allowElement('i')
            ->allowElement('u')
            ->allowElement('s')
            ->allowElement('del')
            ->allowElement('sup')
            ->allowElement('sub')
            ->allowElement('ul')
            ->allowElement('ol', ['start'])
            ->allowElement('li')
            ->allowElement('dl')
            ->allowElement('dt')
            ->allowElement('dd')
            ->allowElement('table')
            ->allowElement('thead')
            ->allowElement('tbody')
            ->allowElement('tfoot')
            ->allowElement('tr')
            ->allowElement('th', ['colspan', 'rowspan', 'scope'])
            ->allowElement('td', ['colspan', 'rowspan'])
            ->allowElement('caption')
            ->allowElement('img', ['src', 'alt', 'title'])
            ->allowRelativeMedias(true)
            ->allowMediaSchemes([])
            ->allowElement('a', ['href', 'title'])
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->forceAttribute('a', 'target', '_blank');

        return $this->sanitizer = new HtmlSanitizer($config);
    }

    private function postProcessHtml(string $html, string $query): string
    {
        if (trim($html) === '') {
            return '';
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML(
            '<!doctype html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) {
            return $html;
        }

        $images = [];
        foreach ($dom->getElementsByTagName('img') as $img) {
            $images[] = $img;
        }
        foreach ($images as $img) {
            $src = trim($img->getAttribute('src'));
            if (! str_starts_with($src, '/biblioteca/imagenes/')) {
                $img->parentNode?->removeChild($img);
                continue;
            }
            $img->setAttribute('loading', 'lazy');
        }

        $tables = [];
        foreach ($dom->getElementsByTagName('table') as $table) {
            $tables[] = $table;
        }
        foreach ($tables as $table) {
            $wrapper = $dom->createElement('div');
            $wrapper->setAttribute('class', 'table-wrap');
            $table->parentNode?->insertBefore($wrapper, $table);
            $wrapper->appendChild($table);
        }

        if ($query !== '') {
            $xpath = new DOMXPath($dom);
            $textNodes = [];
            foreach ($xpath->query('.//text()', $body) ?: [] as $node) {
                if ($node instanceof DOMText && $node->parentNode?->nodeName !== 'mark') {
                    $textNodes[] = $node;
                }
            }
            $pattern = '/('.preg_quote($query, '/').')/iu';
            foreach ($textNodes as $node) {
                $parts = preg_split($pattern, $node->nodeValue, -1, PREG_SPLIT_DELIM_CAPTURE);
                if (!is_array($parts) || count($parts) <= 1) {
                    continue;
                }
                $fragment = $dom->createDocumentFragment();
                foreach ($parts as $idx => $piece) {
                    if ($piece === '') {
                        continue;
                    }
                    if ($idx % 2 === 1) {
                        $mark = $dom->createElement('mark');
                        $mark->appendChild($dom->createTextNode($piece));
                        $fragment->appendChild($mark);
                    } else {
                        $fragment->appendChild($dom->createTextNode($piece));
                    }
                }
                $node->parentNode?->replaceChild($fragment, $node);
            }
        }

        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return $output;
    }

    private function plainText(string $text): string
    {
        $text = preg_replace('/<(?:br|\/(?:td|th|tr|p|li|div|h[1-6]))\b[^>]*>/iu', ' ', $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/^[ \t]*#{1,6}[ \t]+/mu', '', $text) ?? $text;
        $text = preg_replace('/\*{2,3}(.+?)\*{2,3}/u', '$1', $text) ?? $text;
        $text = preg_replace('/(?<![\p{L}\p{N}*])\*(?!\s)([^\n*]+?)(?<!\s)\*(?![\p{L}\p{N}*])/u', '$1', $text) ?? $text;
        $text = preg_replace('/\*{2,}/u', '', $text) ?? $text;
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;

        return trim($text);
    }
}
