<?php

namespace Ingestion;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class Documents
{
    public ?array $usage = null;

    public function __construct(
        private ConnectionInterface $db,
        private Factory $http,
        private string $key,
        private string $storage,
        private BookIndexer $indexer,
        private string $mineruKey = '',
        private string $mineruBaseUrl = 'https://mineru.net/api/v4',
        private string $mineruServiceUrl = '',
        private string $mineruServiceToken = '',
    ) {}

    private function client(int $timeout = 90): PendingRequest
    {
        if (! $this->key) {
            throw new \RuntimeException('LlamaCloud sin configurar');
        }

        return $this->http->baseUrl('https://api.cloud.llamaindex.ai/api')
            ->withToken($this->key)
            ->acceptJson()
            ->timeout($timeout);
    }

    private function mineruClient(int $timeout = 90): PendingRequest
    {
        if (! $this->mineruKey) {
            throw new \RuntimeException('MinerU sin configurar (falta MINERU_API_KEY)');
        }

        return $this->http->baseUrl(rtrim($this->mineruBaseUrl, '/'))
            ->withToken($this->mineruKey)
            ->acceptJson()
            ->timeout($timeout);
    }

    private function mineruServiceClient(int $timeout = 120): PendingRequest
    {
        if (! $this->mineruServiceUrl) {
            throw new \RuntimeException('Servicio Python MinerU sin configurar (falta MINERU_SERVICE_URL)');
        }

        $req = $this->http->baseUrl(rtrim($this->mineruServiceUrl, '/'))
            ->acceptJson()
            ->timeout($timeout);

        return $this->mineruServiceToken !== '' ? $req->withToken($this->mineruServiceToken) : $req;
    }

    private function shouldUseMineruService(array $options = []): bool
    {
        $requested = strtolower((string) ($options['provider'] ?? ''));
        if ($requested === 'llamaparse') {
            return false;
        }
        $envParser = strtolower((string) (getenv('INGESTION_PARSER') ?: ''));
        if ($envParser === 'llamaparse') {
            return false;
        }

        return $this->mineruServiceUrl !== '';
    }

    private function shouldUseMineru(array $options = []): bool
    {
        $requested = strtolower((string) ($options['provider'] ?? ''));
        if ($requested === 'mineru') {
            return true;
        }
        if ($requested === 'llamaparse') {
            return false;
        }
        $envParser = strtolower((string) (getenv('INGESTION_PARSER') ?: ''));
        if ($envParser === 'llamaparse') {
            return false;
        }

        return $this->mineruKey !== '' || $envParser === 'mineru';
    }

    /**
     * @param  array{provider?: string, tier?: string, extract_images?: bool, group_id?: int|null}  $options
     * @return array<string, mixed>
     */
    public function upload(UploadedFile $file, array $options = []): array
    {
        if ($file->getMimeType() === 'text/plain') {
            $rawText = (string) $file->getContent();

            return [
                'body' => '',
                'document' => $rawText,
                'parse_job' => null,
                'parse_options' => json_encode([
                    'tier' => 'local_txt',
                    'extract_images' => false,
                    'original_name' => $file->getClientOriginalName(),
                ], JSON_THROW_ON_ERROR),
            ];
        }

        if ($this->shouldUseMineruService($options)) {
            return $this->uploadMineruService($file, $options);
        }

        if ($this->shouldUseMineru($options)) {
            return $this->uploadMineru($file, $options);
        }

        return $this->uploadLlamaParse($file, $options);
    }

    /**
     * @param  array{tier?: string, extract_images?: bool, group_id?: int|null}  $options
     * @return array<string, mixed>
     */
    private function uploadMineruService(UploadedFile $file, array $options): array
    {
        $rawTier = strtolower((string) ($options['tier'] ?? getenv('MINERU_MODEL_VERSION') ?: 'standard'));
        $tier = match ($rawTier) {
            'flash', 'basic', 'standard', 'advanced' => $rawTier,
            'pipeline' => 'basic',
            'fast' => 'flash',
            'agentic', 'agentic_plus' => 'advanced',
            default => 'standard',
        };
        $extractImages = (bool) ($options['extract_images'] ?? true);

        $startedAt = hrtime(true);
        $realPath = $file->getRealPath();
        $stream = $realPath && is_readable($realPath) ? fopen($realPath, 'rb') : null;
        try {
            $attachment = $stream !== false && $stream !== null ? $stream : $file->getContent();
            $res = $this->mineruServiceClient(180)
                ->attach('file', $attachment, $file->getClientOriginalName())
                ->post('parse', [
                    'tier' => $tier,
                    'extract_images' => $extractImages ? 'true' : 'false',
                ])
                ->throw();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $jobId = (string) ($res->json('job_id') ?? '');
        if ($jobId === '') {
            throw new \RuntimeException('El servicio Python MinerU no devolvió job_id.');
        }

        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $this->usage = [
            'group_id' => $options['group_id'] ?? null,
            'provider' => 'mineru',
            'model' => $tier,
            'extracted_type' => $extractImages ? 'Subida PDF/DOCX a servicio MinerU con figuras' : 'Subida PDF/DOCX a servicio MinerU',
            'request_payload' => [
                'filename' => $file->getClientOriginalName(),
                'size_bytes' => $file->getSize(),
                'tier' => $tier,
                'backend' => 'python_service',
            ],
            'response_payload' => ['job_id' => $jobId, 'short_id' => $res->json('short_id')],
            'duration_ms' => $durationMs,
            'status' => 'succeeded',
        ];

        return [
            'body' => '',
            'parse_job' => 'mineru-py:'.$jobId,
            'parse_options' => json_encode([
                'provider' => 'mineru',
                'backend' => 'python_service',
                'tier' => $tier,
                'extract_images' => $extractImages,
                'original_name' => $file->getClientOriginalName(),
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param  array{tier?: string, extract_images?: bool, group_id?: int|null}  $options
     * @return array<string, mixed>
     */
    private function uploadMineru(UploadedFile $file, array $options): array
    {
        $rawTier = strtolower((string) ($options['tier'] ?? getenv('MINERU_MODEL_VERSION') ?: 'vlm'));
        $modelVersion = match ($rawTier) {
            'pipeline', 'fast' => 'pipeline',
            default => 'vlm',
        };
        $extractImages = (bool) ($options['extract_images'] ?? true);
        $language = (string) (getenv('MINERU_LANGUAGE') ?: 'latin');
        $dataId = 'doc-'.bin2hex(random_bytes(8));

        $startedAt = hrtime(true);
        $batchPayload = [
            'enable_formula' => true,
            'enable_table' => true,
            'language' => $language,
            'model_version' => $modelVersion,
            'files' => [[
                'name' => $file->getClientOriginalName(),
                'data_id' => $dataId,
            ]],
        ];

        $batchRes = $this->mineruClient(60)->post('file-urls/batch', $batchPayload)->throw();
        if (($batchRes->json('code') ?? -1) !== 0) {
            throw new \RuntimeException('MinerU rechazó la subida: '.(string) ($batchRes->json('msg') ?? 'error desconocido'));
        }

        $batchId = (string) ($batchRes->json('data.batch_id') ?? '');
        $uploadUrl = (string) ($batchRes->json('data.file_urls.0') ?? '');
        if ($batchId === '' || $uploadUrl === '') {
            throw new \RuntimeException('MinerU no devolvió batch_id o URL prefirmada de subida.');
        }

        $realPath = $file->getRealPath();
        $stream = $realPath && is_readable($realPath) ? fopen($realPath, 'rb') : null;
        try {
            $body = $stream !== false && $stream !== null ? $stream : $file->getContent();
            $this->http->timeout(180)->send('PUT', $uploadUrl, ['body' => $body])->throw();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $this->usage = [
            'group_id' => $options['group_id'] ?? null,
            'provider' => 'mineru',
            'model' => $modelVersion,
            'extracted_type' => $extractImages ? 'Subida PDF/DOCX a MinerU con extracción de figuras' : 'Subida PDF/DOCX a MinerU',
            'request_payload' => [
                'filename' => $file->getClientOriginalName(),
                'size_bytes' => $file->getSize(),
                'model_version' => $modelVersion,
                'language' => $language,
            ],
            'response_payload' => ['batch_id' => $batchId],
            'duration_ms' => $durationMs,
            'status' => 'succeeded',
        ];

        return [
            'body' => '',
            'parse_job' => 'mineru:'.$batchId,
            'parse_options' => json_encode([
                'provider' => 'mineru',
                'tier' => $modelVersion,
                'model_version' => $modelVersion,
                'extract_images' => $extractImages,
                'original_name' => $file->getClientOriginalName(),
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param  array{tier?: string, extract_images?: bool, group_id?: int|null}  $options
     * @return array<string, mixed>
     */
    private function uploadLlamaParse(UploadedFile $file, array $options): array
    {
        $tier = in_array($options['tier'] ?? null, ['fast', 'cost_effective', 'agentic', 'agentic_plus'], true)
            ? (string) $options['tier']
            : 'cost_effective';
        $extractImages = (bool) ($options['extract_images'] ?? true);

        $startedAt = hrtime(true);
        $realPath = $file->getRealPath();
        $stream = $realPath && is_readable($realPath) ? fopen($realPath, 'rb') : null;

        try {
            $attachment = $stream !== false && $stream !== null ? $stream : $file->getContent();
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
        $this->usage = [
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
        ];

        return [
            'body' => '',
            'parse_job' => $job,
            'parse_options' => json_encode([
                'provider' => 'llamaparse',
                'tier' => $tier,
                'extract_images' => $extractImages,
                'original_name' => $file->getClientOriginalName(),
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Consulta el resultado del parser (MinerU o LlamaParse), guarda páginas indexadas e imágenes extraídas si se pasa el registro Material.
     *
     * @return array<string, mixed>|null
     */
    public function result(string $job, ?object $material = null): ?array
    {
        $options = $material && ! empty($material->parse_options)
            ? (json_decode((string) $material->parse_options, true) ?: [])
            : [];

        if (str_starts_with($job, 'mineru-py:') || ($options['backend'] ?? null) === 'python_service') {
            return $this->resultMineruService($job, $material, $options);
        }

        if (str_starts_with($job, 'mineru:') || ($options['provider'] ?? null) === 'mineru') {
            return $this->resultMineru($job, $material, $options);
        }

        return $this->resultLlamaParse($job, $material, $options);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    private function resultMineruService(string $job, ?object $material, array $options): ?array
    {
        $startedAt = hrtime(true);
        $jobId = str_starts_with($job, 'mineru-py:') ? substr($job, 10) : $job;
        $extractImages = (bool) ($options['extract_images'] ?? ($material !== null));
        $tier = (string) ($options['tier'] ?? 'standard');

        $res = $this->mineruServiceClient(180)->get('parse/'.rawurlencode($jobId))->throw();
        $status = strtolower((string) ($res->json('status') ?? ''));
        if (in_array($status, ['pending', 'running', 'parsing'], true)) {
            return null;
        }
        if ($status !== 'done') {
            $err = trim((string) ($res->json('error') ?? ''));
            throw new \RuntimeException('El servicio MinerU finalizó con estado '.$status.($err !== '' ? ': '.$err : ''));
        }

        $rawPages = $res->json('pages') ?? [];
        $validPages = [];
        foreach (is_array($rawPages) ? $rawPages : [] as $idx => $page) {
            if (! is_array($page)) {
                continue;
            }
            $validPages[] = [
                'page' => max(1, (int) ($page['page'] ?? ($idx + 1))),
                'markdown' => (string) ($page['markdown'] ?? ''),
                'header' => (string) ($page['header'] ?? ''),
                'footer' => (string) ($page['footer'] ?? ''),
            ];
        }

        if ($validPages === []) {
            throw new \RuntimeException('El servicio MinerU no devolvió páginas extraídas.');
        }

        $combinedMarkdown = implode("\n\n", array_column($validPages, 'markdown'));
        if ($material === null) {
            return ['document' => $combinedMarkdown];
        }

        $materialId = (int) $material->id;
        $imagesList = is_array($res->json('images')) ? $res->json('images') : [];
        $savedImagesCount = 0;
        $onReady = function () use ($extractImages, $materialId, $imagesList, &$savedImagesCount): void {
            if ($extractImages && $imagesList !== []) {
                $savedImagesCount = $this->storeMineruServiceImages($materialId, $imagesList);
            }
        };

        $indexStats = $this->indexer->indexPages($materialId, $validPages, microtime(true) + 90, $onReady);
        if ($indexStats === null) {
            return null;
        }

        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $estimatedTokens = max(1, (int) ceil(mb_strlen($combinedMarkdown) / 4));

        $this->usage = [
            'institution_id' => $material->institution_id ?? null,
            'group_id' => $material->group_id ?? null,
            'user_id' => $material->user_id ?? null,
            'material_id' => $materialId,
            'provider' => 'mineru',
            'model' => $tier,
            'extracted_type' => $savedImagesCount > 0
                ? "Extracción MinerU Python ({$indexStats['page_count']} págs. + {$savedImagesCount} figuras)"
                : "Extracción MinerU Python ({$indexStats['page_count']} págs.)",
            'request_payload' => ['job_id' => $jobId, 'tier' => $tier, 'backend' => 'python_service'],
            'response_payload' => [
                'pages_ok' => count($validPages),
                'pages_failed' => 0,
                'sections_indexed' => $indexStats['sections_count'],
                'chunks_indexed' => $indexStats['chunks_count'],
                'images_extracted' => $savedImagesCount,
                'markdown_preview' => mb_substr($combinedMarkdown, 0, 1500),
            ],
            'prompt_tokens' => 0,
            'completion_tokens' => $estimatedTokens,
            'total_tokens' => $estimatedTokens,
            'duration_ms' => $durationMs,
            'status' => 'succeeded',
        ];

        $mergedOptions = [
            ...$options,
            'provider' => 'mineru',
            'backend' => 'python_service',
            'tier' => $tier,
            'total_pages' => count($validPages),
            'valid_pages' => count($validPages),
            'failed_pages' => 0,
            'sections_count' => $indexStats['sections_count'],
            'chunks_count' => $indexStats['chunks_count'],
            'images_count' => $savedImagesCount,
        ];

        return [
            'document' => mb_substr($combinedMarkdown, 0, 64000),
            'page_count' => $indexStats['page_count'],
            'images_count' => $savedImagesCount,
            'parse_options' => json_encode($mergedOptions, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param  array<int, mixed>  $imagesList
     */
    private function storeMineruServiceImages(int $materialId, array $imagesList): int
    {
        $this->db->table('book_images')->where('material_id', $materialId)->delete();
        $saved = 0;

        foreach (array_slice($imagesList, 0, 250) as $idx => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $assetPath = ltrim((string) ($entry['asset_path'] ?? ''), '/');
            $baseName = basename((string) ($entry['filename'] ?? ('figura_'.($idx + 1).'.png')));
            if ($assetPath === '' || $baseName === '') {
                continue;
            }
            try {
                $imgRes = $this->mineruServiceClient(30)->get($assetPath);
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

            $pageNumber = max(1, (int) ($entry['page_number'] ?? 1));
            $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
            if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
                $ext = 'png';
            }
            $mime = (string) ($entry['mime_type'] ?? match ($ext) {
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'gif' => 'image/gif',
                default => 'image/png',
            });

            $safeBase = Str::slug(pathinfo($baseName, PATHINFO_FILENAME)) ?: ('img-'.($idx + 1));
            $storagePath = "book-images/{$materialId}/p{$pageNumber}-{$idx}-{$safeBase}.{$ext}";
            $target = $this->storage.'/'.$storagePath;
            $dir = dirname($target);
            if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
                throw new \RuntimeException('No se pudo crear el directorio de imágenes');
            }
            if (file_put_contents($target, $bytes) === false) {
                throw new \RuntimeException('No se pudo guardar la imagen');
            }

            $this->db->table('book_images')->insert([
                'material_id' => $materialId,
                'section_id' => null,
                'page_number' => $pageNumber,
                'filename' => mb_substr($baseName, 0, 250),
                'storage_path' => $storagePath,
                'mime_type' => $mime,
                'size_bytes' => strlen($bytes),
                'caption' => mb_substr((string) ($entry['caption'] ?? "Figura extraída de la página {$pageNumber}"), 0, 500),
                'created_at' => new \DateTimeImmutable(),
            ]);
            $saved++;
        }

        return $saved;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    private function resultMineru(string $job, ?object $material, array $options): ?array
    {
        $startedAt = hrtime(true);
        $batchId = str_starts_with($job, 'mineru:') ? substr($job, 7) : $job;
        $extractImages = (bool) ($options['extract_images'] ?? ($material !== null));
        $modelVersion = (string) ($options['model_version'] ?? $options['tier'] ?? 'vlm');

        $res = $this->mineruClient(90)->get('extract-results/batch/'.rawurlencode($batchId))->throw();
        if (($res->json('code') ?? -1) !== 0) {
            throw new \RuntimeException('MinerU devolvió error al consultar el lote: '.(string) ($res->json('msg') ?? 'error desconocido'));
        }

        $entry = $res->json('data.extract_result.0');
        if (! is_array($entry)) {
            return null;
        }

        $state = strtolower((string) ($entry['state'] ?? ''));
        if (in_array($state, ['waiting-file', 'pending', 'running', 'converting'], true)) {
            return null;
        }
        if ($state !== 'done') {
            $errMsg = trim((string) ($entry['err_msg'] ?? ''));
            throw new \RuntimeException('MinerU finalizó con estado '.$state.($errMsg !== '' ? ': '.$errMsg : ''));
        }

        $zipUrl = (string) ($entry['full_zip_url'] ?? '');
        if ($zipUrl === '') {
            throw new \RuntimeException('MinerU completó la tarea sin URL de resultados (full_zip_url).');
        }

        $zipRes = $this->http->timeout(180)->get($zipUrl)->throw();
        $tmpZip = tempnam(sys_get_temp_dir(), 'mineru_');
        if ($tmpZip === false) {
            throw new \RuntimeException('No se pudo crear archivo temporal para el ZIP de MinerU.');
        }

        try {
            if (file_put_contents($tmpZip, $zipRes->body()) === false) {
                throw new \RuntimeException('No se pudo guardar el ZIP descargado de MinerU.');
            }

            $parsed = $this->parseMineruZip($tmpZip);
            $validPages = $parsed['pages'];
            $zipImages = $parsed['images'];
            $imageMeta = $parsed['image_meta'];

            if ($validPages === []) {
                throw new \RuntimeException('MinerU no devolvió contenido extraíble del documento.');
            }

            $combinedMarkdown = implode("\n\n", array_column($validPages, 'markdown'));
            if ($material === null) {
                return ['document' => $combinedMarkdown];
            }

            $materialId = (int) $material->id;
            $savedImagesCount = 0;
            $onReady = function () use ($extractImages, $materialId, $tmpZip, $zipImages, $imageMeta, &$savedImagesCount): void {
                if ($extractImages && $zipImages !== []) {
                    $savedImagesCount = $this->storeMineruImages($materialId, $tmpZip, $zipImages, $imageMeta);
                }
            };

            $indexStats = $this->indexer->indexPages($materialId, $validPages, microtime(true) + 90, $onReady);
            if ($indexStats === null) {
                return null;
            }
        } finally {
            @unlink($tmpZip);
        }

        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $estimatedTokens = max(1, (int) ceil(mb_strlen($combinedMarkdown) / 4));

        $this->usage = [
            'institution_id' => $material->institution_id ?? null,
            'group_id' => $material->group_id ?? null,
            'user_id' => $material->user_id ?? null,
            'material_id' => $materialId,
            'provider' => 'mineru',
            'model' => $modelVersion,
            'extracted_type' => $savedImagesCount > 0
                ? "Extracción MinerU ({$indexStats['page_count']} págs. + {$savedImagesCount} figuras)"
                : "Extracción MinerU ({$indexStats['page_count']} págs.)",
            'request_payload' => ['batch_id' => $batchId, 'model_version' => $modelVersion],
            'response_payload' => [
                'pages_ok' => count($validPages),
                'pages_failed' => 0,
                'sections_indexed' => $indexStats['sections_count'],
                'chunks_indexed' => $indexStats['chunks_count'],
                'images_extracted' => $savedImagesCount,
                'markdown_preview' => mb_substr($combinedMarkdown, 0, 1500),
            ],
            'prompt_tokens' => 0,
            'completion_tokens' => $estimatedTokens,
            'total_tokens' => $estimatedTokens,
            'duration_ms' => $durationMs,
            'status' => 'succeeded',
        ];

        $mergedOptions = [
            ...$options,
            'provider' => 'mineru',
            'model_version' => $modelVersion,
            'total_pages' => count($validPages),
            'valid_pages' => count($validPages),
            'failed_pages' => 0,
            'sections_count' => $indexStats['sections_count'],
            'chunks_count' => $indexStats['chunks_count'],
            'images_count' => $savedImagesCount,
        ];

        return [
            'document' => mb_substr($combinedMarkdown, 0, 64000),
            'page_count' => $indexStats['page_count'],
            'images_count' => $savedImagesCount,
            'parse_options' => json_encode($mergedOptions, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return array{
     *     pages: list<array{page: int, markdown: string, header: string, footer: string}>,
     *     images: array<string, string>,
     *     image_meta: array<string, array{page: int, caption: string}>
     * }
     */
    private function parseMineruZip(string $zipPath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('No se pudo abrir el paquete ZIP devuelto por MinerU.');
        }

        try {
            $contentListJson = null;
            $fallbackMd = null;
            $images = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if ($name === '' || str_ends_with($name, '/') || str_contains($name, '__MACOSX/')) {
                    continue;
                }
                $lower = strtolower($name);
                if (str_ends_with($lower, '_content_list.json') || basename($lower) === 'content_list.json') {
                    $contentListJson = $zip->getFromIndex($i);
                } elseif (str_ends_with($lower, '.md') && ($fallbackMd === null || basename($lower) === 'full.md')) {
                    $fallbackMd = $zip->getFromIndex($i);
                } elseif (preg_match('#(?:^|/)images/([^/]+\.(?:png|jpe?g|webp|gif))$#i', $name, $m)) {
                    $images[$m[1]] = $name;
                }
            }

            $imageMeta = [];
            if (is_string($contentListJson) && trim($contentListJson) !== '') {
                $blocks = json_decode($contentListJson, true);
                if (is_array($blocks) && $blocks !== []) {
                    $pages = $this->buildMineruPages($blocks, $imageMeta);
                    if ($pages !== []) {
                        return ['pages' => $pages, 'images' => $images, 'image_meta' => $imageMeta];
                    }
                }
            }

            $markdown = is_string($fallbackMd) ? trim($fallbackMd) : '';
            if ($markdown === '') {
                return ['pages' => [], 'images' => $images, 'image_meta' => $imageMeta];
            }

            return [
                'pages' => [['page' => 1, 'markdown' => $markdown, 'header' => '', 'footer' => '']],
                'images' => $images,
                'image_meta' => $imageMeta,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<int, mixed>  $blocks
     * @param  array<string, array{page: int, caption: string}>  $imageMeta
     * @return list<array{page: int, markdown: string, header: string, footer: string}>
     */
    private function buildMineruPages(array $blocks, array &$imageMeta): array
    {
        $byPage = [];
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            $pageNum = max(1, ((int) ($block['page_idx'] ?? 0)) + 1);
            $byPage[$pageNum] ??= ['blocks' => [], 'headers' => [], 'footers' => []];

            $type = strtolower((string) ($block['type'] ?? 'text'));
            if ($type === 'discarded') {
                $discarded = trim((string) ($block['text'] ?? ''));
                if ($discarded !== '') {
                    if (preg_match('/^[1-9][0-9]{0,4}$/D', $discarded)) {
                        $byPage[$pageNum]['footers'][] = $discarded;
                    } else {
                        $byPage[$pageNum]['headers'][] = $discarded;
                    }
                }
                continue;
            }

            $rendered = $this->renderMineruBlock($block, $pageNum, $imageMeta);
            if ($rendered !== '') {
                $byPage[$pageNum]['blocks'][] = $rendered;
            }
        }

        ksort($byPage);
        $pages = [];
        foreach ($byPage as $pageNum => $bucket) {
            $markdown = trim(implode("\n\n", $bucket['blocks']));
            if ($markdown === '') {
                continue;
            }
            $pages[] = [
                'page' => $pageNum,
                'markdown' => $markdown,
                'header' => implode(' · ', array_unique($bucket['headers'])),
                'footer' => $bucket['footers'][0] ?? '',
            ];
        }

        return $pages;
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<string, array{page: int, caption: string}>  $imageMeta
     */
    private function renderMineruBlock(array $block, int $pageNum, array &$imageMeta): string
    {
        $type = strtolower((string) ($block['type'] ?? 'text'));

        if ($type === 'image') {
            $imgPath = trim((string) ($block['img_path'] ?? ''));
            $captions = $this->joinTextList($block['image_caption'] ?? $block['img_caption'] ?? []);
            $footnotes = $this->joinTextList($block['image_footnote'] ?? $block['img_footnote'] ?? []);
            if ($imgPath === '') {
                return trim(implode("\n", array_filter([$captions, $footnotes])));
            }
            $base = basename($imgPath);
            $alt = $captions !== '' ? $captions : "Figura de la página {$pageNum}";
            $imageMeta[$base] = ['page' => $pageNum, 'caption' => $alt];
            $parts = ['!['.str_replace(["\r", "\n", '[', ']'], [' ', ' ', '(', ')'], $alt).'](images/'.$base.')'];
            if ($captions !== '') {
                $parts[] = '*'.$captions.'*';
            }
            if ($footnotes !== '') {
                $parts[] = $footnotes;
            }

            return implode("\n\n", $parts);
        }

        if ($type === 'table') {
            $caption = $this->joinTextList($block['table_caption'] ?? []);
            $body = trim((string) ($block['table_body'] ?? $block['text'] ?? ''));
            $footnote = $this->joinTextList($block['table_footnote'] ?? []);
            $parts = [];
            if ($caption !== '') {
                $parts[] = $caption;
            }
            if ($body !== '') {
                $parts[] = $body;
            } elseif (! empty($block['img_path'])) {
                $base = basename((string) $block['img_path']);
                $alt = $caption !== '' ? $caption : "Tabla de la página {$pageNum}";
                $imageMeta[$base] = ['page' => $pageNum, 'caption' => $alt];
                $parts[] = '!['.str_replace(["\r", "\n", '[', ']'], [' ', ' ', '(', ')'], $alt).'](images/'.$base.')';
            }
            if ($footnote !== '') {
                $parts[] = $footnote;
            }

            return implode("\n\n", $parts);
        }

        if ($type === 'list' && is_array($block['list_items'] ?? null)) {
            $items = array_values(array_filter(array_map(
                fn ($item): string => trim((string) $item),
                $block['list_items'],
            ), fn (string $item): bool => $item !== ''));

            return implode("\n", array_map(fn (string $item): string => '- '.$item, $items));
        }

        if ($type === 'code') {
            $body = trim((string) ($block['code_body'] ?? $block['text'] ?? ''));

            return $body !== '' ? "```\n{$body}\n```" : '';
        }

        $text = trim((string) ($block['text'] ?? ''));
        if ($text === '') {
            return '';
        }

        $level = isset($block['text_level']) ? (int) $block['text_level'] : 0;
        if ($level >= 1) {
            return str_repeat('#', min(6, $level)).' '.$text;
        }

        return $text;
    }

    private function joinTextList(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (! is_array($value)) {
            return '';
        }

        return trim(implode(' ', array_filter(array_map(
            fn ($item): string => trim((string) $item),
            $value,
        ), fn (string $item): bool => $item !== '')));
    }

    /**
     * @param  array<string, string>  $zipImages
     * @param  array<string, array{page: int, caption: string}>  $imageMeta
     */
    private function storeMineruImages(int $materialId, string $zipPath, array $zipImages, array $imageMeta): int
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return 0;
        }

        try {
            $this->db->table('book_images')->where('material_id', $materialId)->delete();
            $saved = 0;
            $idx = 0;

            foreach (array_slice($zipImages, 0, 250, true) as $baseName => $entryName) {
                $bytes = $zip->getFromName($entryName);
                if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 15_000_000) {
                    continue;
                }

                $meta = $imageMeta[$baseName] ?? null;
                $pageNumber = $meta['page'] ?? $this->inferImagePage([], $baseName);
                $caption = $meta['caption'] ?? "Figura extraída de la página {$pageNumber}";

                $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
                if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
                    $ext = 'png';
                }
                $mime = match ($ext) {
                    'jpg', 'jpeg' => 'image/jpeg',
                    'webp' => 'image/webp',
                    'gif' => 'image/gif',
                    default => 'image/png',
                };

                $safeBase = Str::slug(pathinfo($baseName, PATHINFO_FILENAME)) ?: ('img-'.($idx + 1));
                $storagePath = "book-images/{$materialId}/p{$pageNumber}-{$idx}-{$safeBase}.{$ext}";
                $target = $this->storage.'/'.$storagePath;
                $dir = dirname($target);
                if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
                    throw new \RuntimeException('No se pudo crear el directorio de imágenes');
                }
                if (file_put_contents($target, $bytes) === false) {
                    throw new \RuntimeException('No se pudo guardar la imagen');
                }

                $this->db->table('book_images')->insert([
                    'material_id' => $materialId,
                    'section_id' => null,
                    'page_number' => $pageNumber,
                    'filename' => mb_substr($baseName, 0, 250),
                    'storage_path' => $storagePath,
                    'mime_type' => $mime,
                    'size_bytes' => strlen($bytes),
                    'caption' => mb_substr($caption, 0, 500),
                    'created_at' => new \DateTimeImmutable(),
                ]);
                $saved++;
                $idx++;
            }

            return $saved;
        } finally {
            $zip->close();
        }
    }

    /**
     * Consulta el resultado de LlamaParse v2 (respaldo heredado).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    private function resultLlamaParse(string $job, ?object $material, array $options): ?array
    {
        $startedAt = hrtime(true);
        $extractImages = (bool) ($options['extract_images'] ?? ($material !== null));
        $tier = (string) ($options['tier'] ?? 'cost_effective');

        $expand = $extractImages ? 'markdown,images_content_metadata' : 'markdown';
        $res = $this->client(120)->get('v2/parse/' . rawurlencode($job), ['expand' => $expand])->throw();
        $status = $res->json('job.status');

        if (in_array($status, ['PENDING', 'RUNNING', 'QUEUED'], true)) {
            return null;
        }
        if ($status !== 'COMPLETED') {
            throw new \RuntimeException('LlamaParse finalizó con estado ' . $status);
        }

        $rawPages = collect($res->json('markdown.pages') ?? []);
        $validPages = $rawPages
            ->values()
            ->filter(fn($page): bool => ! (isset($page['success']) && ! $page['success']))
            ->map(fn($page, int $idx): array => [
                'page' => (int) ($page['page'] ?? $page['page_number'] ?? ($idx + 1)),
                'markdown' => (string) ($page['markdown'] ?? ''),
                'header' => (string) ($page['header'] ?? ''),
                'footer' => (string) ($page['footer'] ?? ''),
            ])
            ->values();

        if ($validPages->isEmpty()) {
            throw new \RuntimeException('Ninguna página pudo extraerse del documento.');
        }

        $totalPages = $rawPages->count();
        $failedPages = $totalPages - $validPages->count();
        $combinedMarkdown = $validPages->pluck('markdown')->implode("\n");

        if ($material === null) {
            return ['document' => $combinedMarkdown];
        }

        $materialId = (int) $material->id;
        $savedImagesCount = 0;
        $onReady = function () use ($extractImages, $res, $materialId, &$savedImagesCount): void {
            if ($extractImages) {
                $entries = $res->json('images_content_metadata.images') ?? $res->json('images_content_metadata') ?? [];
                if (is_array($entries)) {
                    $savedImagesCount = $this->storeExtractedImages($materialId, $entries);
                }
            }
        };
        $indexStats = $this->indexer->indexPages($materialId, $validPages->all(),
            microtime(true) + 90, $onReady);
        if ($indexStats === null) {
            return null;
        }
        $durationMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
        $estimatedTokens = max(1, (int) ceil(mb_strlen($combinedMarkdown) / 4));

        $this->usage = [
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
            'duration_ms' => $durationMs,
            'status' => 'succeeded',
        ];

        $mergedOptions = [
            ...$options,
            'total_pages' => $totalPages,
            'valid_pages' => $validPages->count(),
            'failed_pages' => $failedPages,
            'sections_count' => $indexStats['sections_count'],
            'chunks_count' => $indexStats['chunks_count'],
            'images_count' => $savedImagesCount,
        ];

        return [
            'document' => mb_substr($combinedMarkdown, 0, 64000),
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
        $this->db->table('book_images')->where('material_id', $materialId)->delete();
        $saved = 0;

        foreach (array_slice($entries, 0, 250) as $idx => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $url = $entry['presigned_url'] ?? $entry['url'] ?? null;
            if (! is_string($url) || $url === '') {
                continue;
            }

            $rawName = (string) ($entry['filename'] ?? $entry['file_name'] ?? ('figura_' . ($idx + 1) . '.png'));
            $pageNumber = $this->inferImagePage($entry, $rawName);

            try {
                $imgRes = $this->http->timeout(25)->get($url);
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

            $safeBase = Str::slug(pathinfo($rawName, PATHINFO_FILENAME)) ?: ('img-' . ($idx + 1));
            $storagePath = "book-images/{$materialId}/p{$pageNumber}-{$idx}-{$safeBase}.{$ext}";
            $target = $this->storage.'/'.$storagePath;
            $dir = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new \RuntimeException('No se pudo crear el directorio de imágenes');
            }
            if (file_put_contents($target, $bytes) === false) {
                throw new \RuntimeException('No se pudo guardar la imagen');
            }

            $this->db->table('book_images')->insert([
                'material_id' => $materialId,
                'section_id' => null,
                'page_number' => $pageNumber,
                'filename' => mb_substr(basename($rawName), 0, 250),
                'storage_path' => $storagePath,
                'mime_type' => $mime,
                'size_bytes' => strlen($bytes),
                'caption' => isset($entry['caption']) ? mb_substr((string) $entry['caption'], 0, 500) : "Figura extraída de la página {$pageNumber}",
                'created_at' => new \DateTimeImmutable(),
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
}
