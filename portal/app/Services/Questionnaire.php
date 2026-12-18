<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class Questionnaire
{
    private function client(int $timeout = 90): PendingRequest
    {
        if (! config('exam.llama_key')) {
            throw new \RuntimeException('LlamaCloud sin configurar');
        }

        return Http::baseUrl('https://api.cloud.llamaindex.ai/api')
            ->withToken(config('exam.llama_key'))
            ->acceptJson()
            ->timeout($timeout);
    }

    /**
     * @param  array{tier?: string, extract_images?: bool, group_id?: int|null}  $options
     * @return array<string, mixed>
     */
    public function upload(TemporaryUploadedFile $file, array $options = []): array
    {
        $tier = in_array($options['tier'] ?? null, ['fast', 'cost_effective', 'agentic', 'agentic_plus'], true)
            ? (string) $options['tier']
            : (string) config('exam.llama_tier', 'cost_effective');
        $extractImages = (bool) ($options['extract_images'] ?? true);

        if ($file->getMimeType() === 'text/plain') {
            $rawText = (string) $file->get();
            $parsed = $this->parse($rawText);

            return [
                ...$parsed,
                'parse_job' => null,
                'parse_options' => json_encode([
                    'tier' => 'local_txt',
                    'extract_images' => false,
                    'original_name' => $file->getClientOriginalName(),
                ], JSON_THROW_ON_ERROR),
            ];
        }

        $startedAt = hrtime(true);
        $realPath = $file->getRealPath();
        $stream = $realPath && is_readable($realPath) ? fopen($realPath, 'rb') : null;

        try {
            $attachment = $stream !== false && $stream !== null ? $stream : $file->get();
            $id = $this->client(180)
                ->attach('file', $attachment, $file->getClientOriginalName())
                ->post('v1/beta/files', ['purpose' => 'parse'])
                ->throw()
                ->json('id');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $id) {
            throw new \RuntimeException('LlamaCloud no devolvió identificador de archivo.');
        }

        $parsePayload = [
            'file_id' => $id,
            'tier' => $tier,
            'version' => 'latest',
        ];
        if ($extractImages) {
            $parsePayload['output_options'] = [
                'images_to_save' => ['embedded'],
            ];
        }

        $job = $this->client(60)->post('v2/parse', $parsePayload)->throw()->json('id');
        if (! $job) {
            throw new \RuntimeException('LlamaCloud no devolvió identificador de extracción.');
        }

        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        app(ApiUsageLogger::class)->record([
            'group_id' => $options['group_id'] ?? null,
            'provider' => 'llamaparse',
            'model' => $tier,
            'extracted_type' => $extractImages ? 'Subida PDF/DOCX con extracción de imágenes' : 'Subida PDF/DOCX a Markdown',
            'request_payload' => [
                'filename' => $file->getClientOriginalName(),
                'size_bytes' => $file->getSize(),
                'parse_payload' => $parsePayload,
            ],
            'response_payload' => ['file_id' => $id, 'job_id' => $job],
            'duration_ms' => $durationMs,
            'status' => 'succeeded',
        ]);

        return [
            'body' => '',
            'parse_job' => $job,
            'parse_options' => json_encode([
                'tier' => $tier,
                'extract_images' => $extractImages,
                'original_name' => $file->getClientOriginalName(),
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Consulta el resultado de LlamaParse v2, guarda páginas indexadas e imágenes extraídas si se pasa el registro Material.
     *
     * @return array<string, mixed>|null
     */
    public function result(string $job, ?object $material = null): ?array
    {
        $startedAt = hrtime(true);
        $options = $material && ! empty($material->parse_options)
            ? (json_decode((string) $material->parse_options, true) ?: [])
            : [];
        $extractImages = (bool) ($options['extract_images'] ?? ($material !== null));
        $tier = (string) ($options['tier'] ?? config('exam.llama_tier', 'cost_effective'));

        $expand = $extractImages ? 'markdown,images_content_metadata' : 'markdown';
        $res = $this->client(120)->get('v2/parse/'.rawurlencode($job), ['expand' => $expand])->throw();
        $status = $res->json('job.status');

        if (in_array($status, ['PENDING', 'RUNNING', 'QUEUED'], true)) {
            return null;
        }
        if ($status !== 'COMPLETED') {
            throw new \RuntimeException('LlamaParse finalizó con estado '.$status);
        }

        $rawPages = collect($res->json('markdown.pages') ?? []);
        $validPages = $rawPages
            ->values()
            ->filter(fn ($page): bool => ! (isset($page['success']) && ! $page['success']))
            ->map(fn ($page, int $idx): array => [
                'page' => (int) ($page['page'] ?? $page['page_number'] ?? ($idx + 1)),
                'markdown' => (string) ($page['markdown'] ?? ''),
            ])
            ->values();

        if ($validPages->isEmpty()) {
            throw new \RuntimeException('Ninguna página pudo extraerse del documento.');
        }

        $totalPages = $rawPages->count();
        $failedPages = $totalPages - $validPages->count();
        $combinedMarkdown = $validPages->pluck('markdown')->implode("\n");
        $parsed = $this->parse($combinedMarkdown, $validPages->count() > 15);

        if ($material === null) {
            return $parsed;
        }

        $materialId = (int) $material->id;
        $savedImagesCount = 0;
        if ($extractImages) {
            $imageEntries = $res->json('images_content_metadata.images')
                ?? $res->json('images_content_metadata')
                ?? [];
            if (is_array($imageEntries)) {
                $savedImagesCount = $this->storeExtractedImages($materialId, $imageEntries);
            }
        }

        $indexStats = app(BookIndexer::class)->indexPages($materialId, $validPages->all());
        $credits = $validPages->count() * ApiUsageLogger::llamaCreditsPerPage($tier);
        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $estimatedTokens = max(1, (int) ceil(mb_strlen($combinedMarkdown) / 4));

        app(ApiUsageLogger::class)->record([
            'institution_id' => $material->institution_id ?? null,
            'group_id' => $material->group_id ?? null,
            'user_id' => $material->user_id ?? null,
            'material_id' => $materialId,
            'provider' => 'llamaparse',
            'model' => $tier,
            'extracted_type' => $savedImagesCount > 0
                ? "Extracción libro ({$validPages->count()} págs. + {$savedImagesCount} imágenes)"
                : "Extracción documento ({$validPages->count()} págs.)",
            'request_payload' => ['job_id' => $job, 'expand' => $expand, 'tier' => $tier],
            'response_payload' => [
                'pages_ok' => $validPages->count(),
                'pages_failed' => $failedPages,
                'sections_indexed' => $indexStats['sections_count'],
                'chunks_indexed' => $indexStats['chunks_count'],
                'images_extracted' => $savedImagesCount,
                'markdown_preview' => mb_substr($combinedMarkdown, 0, 1500),
            ],
            'prompt_tokens' => 0,
            'completion_tokens' => $estimatedTokens,
            'total_tokens' => $estimatedTokens,
            'credits_used' => $credits,
            'duration_ms' => $durationMs,
            'status' => 'succeeded',
        ]);

        $mergedOptions = [
            ...$options,
            'total_pages' => $totalPages,
            'valid_pages' => $validPages->count(),
            'failed_pages' => $failedPages,
            'sections_count' => $indexStats['sections_count'],
            'chunks_count' => $indexStats['chunks_count'],
            'images_count' => $savedImagesCount,
        ];

        $storedDocument = mb_strlen($parsed['document']) > 64000
            ? mb_substr($parsed['document'], 0, 64000)
            : $parsed['document'];

        return [
            'body' => $parsed['body'],
            'expected' => $parsed['expected'],
            'document' => $storedDocument,
            'page_count' => $indexStats['page_count'],
            'images_count' => $savedImagesCount,
            'parse_options' => json_encode($mergedOptions, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Descarga y almacena las imágenes reales extraídas por LlamaParse del PDF.
     *
     * @param  array<int, mixed>  $entries
     */
    private function storeExtractedImages(int $materialId, array $entries): int
    {
        DB::table('book_images')->where('material_id', $materialId)->delete();
        $saved = 0;

        foreach (array_slice($entries, 0, 250) as $idx => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $url = $entry['presigned_url'] ?? $entry['url'] ?? null;
            if (! is_string($url) || $url === '') {
                continue;
            }

            $rawName = (string) ($entry['filename'] ?? $entry['file_name'] ?? ('figura_'.($idx + 1).'.png'));
            $pageNumber = $this->inferImagePage($entry, $rawName);

            try {
                $imgRes = Http::timeout(25)->get($url);
                if (! $imgRes->successful()) {
                    continue;
                }
                $bytes = $imgRes->body();
                if ($bytes === '' || strlen($bytes) > 15_000_000) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }

            $ext = strtolower(pathinfo(parse_url($rawName, PHP_URL_PATH) ?: $rawName, PATHINFO_EXTENSION));
            if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
                $ext = 'png';
            }
            $mime = match ($ext) {
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'gif' => 'image/gif',
                default => 'image/png',
            };

            $safeBase = Str::slug(pathinfo($rawName, PATHINFO_FILENAME)) ?: ('img-'.($idx + 1));
            $storagePath = "book-images/{$materialId}/p{$pageNumber}-{$idx}-{$safeBase}.{$ext}";
            Storage::disk('local')->put($storagePath, $bytes);

            DB::table('book_images')->insert([
                'material_id' => $materialId,
                'section_id' => null,
                'page_number' => $pageNumber,
                'filename' => mb_substr(basename($rawName), 0, 250),
                'storage_path' => $storagePath,
                'mime_type' => $mime,
                'size_bytes' => strlen($bytes),
                'caption' => isset($entry['caption']) ? mb_substr((string) $entry['caption'], 0, 500) : "Figura extraída de la página {$pageNumber}",
                'created_at' => now(),
            ]);
            $saved++;
        }

        return $saved;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function inferImagePage(array $entry, string $filename): int
    {
        foreach (['page_number', 'page', 'pageNumber', 'index'] as $key) {
            if (isset($entry[$key]) && is_numeric($entry[$key]) && (int) $entry[$key] > 0) {
                return (int) $entry[$key];
            }
        }

        if (preg_match('/(?:page|pag|p)[_-]?(\d+)/i', $filename, $m)) {
            return max(1, (int) $m[1]);
        }

        return 1;
    }

    /**
     * @return array{body: string, expected: string, document: string}
     */
    public function parse(string $text, bool $isLargeBook = false): array
    {
        $questions = [];
        $answers = [];
        $knowledge = [];
        $lines = preg_split('/\R/u', $text);
        if ($lines === false) {
            throw new \RuntimeException('Documento inválido');
        }
        foreach ($lines as $line) {
            $line = trim($line, " *#\t");
            if ($line === '') {
                continue;
            }
            $answer = '';
            if (str_starts_with($line, '|')) {
                $cells = array_map('trim', explode('|', trim($line, '|')));
                $index = is_numeric(rtrim($cells[0], '.')) ? 1 : 0;
                $line = trim($cells[$index] ?? '', '* ');
                if (preg_match('/^(?:preguntas?|question|nro|n[º°]|#|[-: ]+)$/iu', $line)) {
                    continue;
                }
                $answer = $cells[$index + 1] ?? '';
            } elseif (preg_match('/^(?:respuesta(?: esperada| oficial)?|solución|answer|r)\s*\d*\**\s*[:.\-]\s*\**\s*(.*)$/iu', $line, $m)) {
                if ($answers) {
                    $answers[count($answers) - 1] = trim($m[1]);
                }

                continue;
            } else {
                $numbered = preg_match('/^(?:\d+[.)]\s*|(?:pregunta|question|p)\s*\d*\**\s*[:.\-]\s*|[-*]\s+)(.+)$/iu', $line, $m);
                if ($numbered) {
                    $line = $m[1];
                }
                $pair = preg_split('/\s+(?:respuesta(?: esperada)?|answer|solución)\s*:\s*/iu', $line, 2);
                $line = $pair[0];
                $answer = $pair[1] ?? '';
                if (! $numbered && ! str_ends_with($line, '?')) {
                    $knowledge[] = $line;

                    continue;
                }
                if ($isLargeBook && ! str_ends_with($line, '?')) {
                    $knowledge[] = $line;

                    continue;
                }
            }
            $line = trim($line, " *\t");
            if ($line === '' || ($isLargeBook && mb_strlen($line) > 480)) {
                continue;
            }
            $questions[] = $line;
            $knowledge[] = $line;
            $answers[] = $answer !== '' ? $answer : '-';
        }

        if ($isLargeBook && count($questions) > 30) {
            $questions = array_slice($questions, 0, 30);
            $answers = array_slice($answers, 0, 30);
        }

        return [
            'body' => implode("\n", $questions),
            'expected' => implode("\n", $answers),
            'document' => implode("\n", $knowledge),
        ];
    }

    public static function checkExpected(string $body, ?string $expected): void
    {
        if (blank($expected)) {
            return;
        }
        $questions = preg_split('/\R/u', trim($body));
        $answers = preg_split('/\R/u', trim($expected));
        if (count($answers) !== count(array_filter($questions, fn ($q) => trim($q) !== '')) || in_array('', array_map('trim', $answers), true)) {
            throw ValidationException::withMessages(['mountedActionsData.0.expected' => 'Usa una línea por pregunta. Escribe un guion si falta una respuesta.']);
        }
    }

    /**
     * @return list<string>
     */
    public static function validate(string $text, string $key = 'questions'): array
    {
        $lines = collect(preg_split('/\R/u', $text))->map(fn ($line) => trim($line))->reject(fn ($line) => $line === '')->values();
        if ($lines->isEmpty() || $lines->count() > 30 || $lines->contains(fn ($line) => mb_strlen($line) > 500)) {
            throw ValidationException::withMessages([$key => 'Usa de 1 a 30 preguntas de hasta 500 caracteres, una por línea.']);
        }

        return $lines->all();
    }
}
