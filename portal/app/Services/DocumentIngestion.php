<?php

namespace App\Services;

use App\Http\Integrations\Mineru\MineruConnector;
use App\Http\Integrations\Mineru\Requests\CreateBatchUploadRequest;
use App\Http\Integrations\Mineru\Requests\CreateUrlExtractTaskRequest;
use App\Http\Integrations\Mineru\Requests\DownloadZipRequest;
use App\Http\Integrations\Mineru\Requests\GetBatchResultRequest;
use App\Http\Integrations\Mineru\Requests\GetTaskResultRequest;
use App\Http\Integrations\Mineru\Requests\UploadPresignedFileRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Response;
use Saloon\Http\SoloRequest;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class DocumentIngestion
{
    public const QUEUED_UPLOAD_STATE = 'queued:upload';

    public const MAX_PAGES_PER_TASK = 200;

    public const MAX_IMAGES_PER_BOOK = 2000;

    public function __construct(
        private MineruConnector $mineru,
        private BookIndexer $indexer,
        private ApiUsageLogger $usageLogger,
    ) {}

    private function sendSolo(SoloRequest $request): Response
    {
        $mock = $this->mineru->getMockClient();

        return $mock instanceof MockClient ? $request->withMockClient($mock)->send() : $request->send();
    }

    /**
     * Valida y guarda un archivo en disco local para subirlo a MinerU en segundo plano (sin bloquear la petición HTTP).
     * Los TXT se devuelven listos de inmediato sin pasar por MinerU.
     *
     * @param  array{tier?: string, extract_images?: bool}  $options
     * @return array<string, mixed>
     */
    public function stageUpload(UploadedFile $file, array $options = []): array
    {
        if (! $file->isValid() || $file->getSize() > 150 * 1024 * 1024
            || ! in_array($file->getMimeType(), ['text/plain', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true)) {
            throw new \InvalidArgumentException('Archivo inválido');
        }

        if ($file->getMimeType() === 'text/plain') {
            return [
                'body' => '',
                'document' => (string) $file->getContent(),
                'parse_job' => null,
                'parse_options' => json_encode([
                    'tier' => 'local_txt',
                    'extract_images' => false,
                    'original_name' => $file->getClientOriginalName(),
                ], JSON_THROW_ON_ERROR),
            ];
        }

        $modelVersion = strtolower((string) ($options['tier'] ?? config('exam.mineru_model', 'vlm'))) === 'pipeline' ? 'pipeline' : 'vlm';
        $extractImages = (bool) ($options['extract_images'] ?? true);
        $ext = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        $ext = in_array($ext, ['pdf', 'docx'], true) ? $ext : 'pdf';
        $pendingPath = 'pending-uploads/'.Str::uuid().'.'.$ext;

        $realPath = $file->getRealPath();
        $stream = $realPath && is_readable($realPath) ? fopen($realPath, 'rb') : null;
        try {
            if (is_resource($stream)) {
                Storage::disk('local')->writeStream($pendingPath, $stream);
            } else {
                Storage::disk('local')->put($pendingPath, (string) $file->getContent());
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [
            'body' => '',
            'parse_job' => self::QUEUED_UPLOAD_STATE,
            'pending_path' => $pendingPath,
            'original_name' => $file->getClientOriginalName(),
            'tier' => $modelVersion,
            'extract_images' => $extractImages,
            'parse_options' => json_encode([
                'provider' => 'mineru',
                'tier' => $modelVersion,
                'extract_images' => $extractImages,
                'original_name' => $file->getClientOriginalName(),
                'pending_path' => $pendingPath,
            ], JSON_THROW_ON_ERROR),
        ];
    }

    private function canUsePublicUrlPull(?int $materialId): bool
    {
        if (! $materialId) {
            return false;
        }
        $appUrl = (string) config('app.url', '');
        $parts = parse_url($appUrl);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $scheme === 'https'
            && $host !== ''
            && ! in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            && ! str_ends_with($host, '.test')
            && ! str_ends_with($host, '.local');
    }

    public function countPdfPages(string $absolutePath): int
    {
        if (! is_readable($absolutePath) || strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)) !== 'pdf') {
            return 0;
        }

        if (function_exists('exec')) {
            $out = [];
            $code = 1;
            @exec('pdfinfo '.escapeshellarg($absolutePath).' 2>/dev/null', $out, $code);
            if ($code === 0) {
                foreach ($out as $line) {
                    if (preg_match('/^Pages:\s+(\d+)/i', trim($line), $m)) {
                        return max(0, (int) $m[1]);
                    }
                }
            }
        }

        // Fallback ligero en PHP para pruebas/entornos sin poppler-utils
        $content = @file_get_contents($absolutePath);
        if (! is_string($content) || $content === '') {
            return 0;
        }
        if (preg_match_all('/\/Type\s*\/Page\b(?!s)/', $content, $matches) && count($matches[0]) > 0) {
            return count($matches[0]);
        }
        if (preg_match_all('/\/Count\s+(\d+)/', $content, $counts) && $counts[1] !== []) {
            return max(array_map('intval', $counts[1]));
        }

        return 0;
    }

    /**
     * @return list<array{range: string|null, offset: int}>
     */
    private function buildPageChunks(string $storagePath): array
    {
        $totalPages = $this->countPdfPages(Storage::disk('local')->path($storagePath));
        if ($totalPages <= self::MAX_PAGES_PER_TASK) {
            return [['range' => null, 'offset' => 0]];
        }

        $chunks = [];
        for ($start = 1; $start <= $totalPages; $start += self::MAX_PAGES_PER_TASK) {
            $end = min($totalPages, $start + self::MAX_PAGES_PER_TASK - 1);
            $chunks[] = ['range' => "{$start}-{$end}", 'offset' => $start - 1];
        }

        return $chunks;
    }

    /**
     * Sube o registra en MinerU un archivo previamente guardado en Storage::disk('local') (usado por el Job en cola).
     * En producción HTTPS pública entrega una URL firmada temporal para que MinerU descargue el archivo sin timeout en el worker.
     * Si el PDF supera 200 páginas, lo divide automáticamente en bloques con `page_ranges`.
     *
     * @param  array{material_id?: int|null, tier?: string, extract_images?: bool, group_id?: int|null, user_id?: int|null, institution_id?: int|null}  $options
     * @return array{parse_job: string, parse_options: string}
     */
    public function uploadStoredFile(string $storagePath, string $originalName, array $options = []): array
    {
        if (! Storage::disk('local')->exists($storagePath)) {
            throw new \RuntimeException('No se encontró el archivo pendiente de subida.');
        }

        $modelVersion = strtolower((string) ($options['tier'] ?? config('exam.mineru_model', 'vlm'))) === 'pipeline' ? 'pipeline' : 'vlm';
        $extractImages = (bool) ($options['extract_images'] ?? true);
        $language = (string) config('exam.mineru_language', 'latin');
        $sizeBytes = (int) Storage::disk('local')->size($storagePath);
        $materialId = isset($options['material_id']) ? (int) $options['material_id'] : null;

        $startedAt = hrtime(true);

        if ($this->canUsePublicUrlPull($materialId)) {
            $signedUrl = URL::temporarySignedRoute('mineru.source', now()->addHours(6), [
                'material' => $materialId,
                'filename' => basename($storagePath),
            ]);
            $chunks = $this->buildPageChunks($storagePath);
            $tasks = [];
            foreach ($chunks as $chunk) {
                $taskRes = $this->mineru->send(new CreateUrlExtractTaskRequest(
                    url: $signedUrl,
                    modelVersion: $modelVersion,
                    language: $language,
                    pageRanges: $chunk['range'],
                ));
                if (($taskRes->json('code') ?? -1) !== 0) {
                    throw new \RuntimeException('MinerU rechazó la tarea por URL: '.(string) ($taskRes->json('msg') ?? 'error'));
                }
                $taskId = (string) ($taskRes->json('data.task_id') ?? '');
                if ($taskId === '') {
                    throw new \RuntimeException('MinerU no devolvió task_id.');
                }
                $tasks[] = [
                    'task_id' => $taskId,
                    'range' => $chunk['range'],
                    'offset' => $chunk['offset'],
                ];
            }

            $isMulti = count($tasks) > 1;
            $parseJob = $isMulti ? 'tasks:'.$tasks[0]['task_id'] : 'task:'.$tasks[0]['task_id'];

            $this->usageLogger->record([
                'institution_id' => $options['institution_id'] ?? null,
                'group_id' => $options['group_id'] ?? null,
                'user_id' => $options['user_id'] ?? null,
                'material_id' => $materialId,
                'provider' => 'mineru',
                'model' => $modelVersion,
                'extracted_type' => $isMulti
                    ? 'Envío PDF a MinerU en '.count($tasks).' bloques (URL firmada)'
                    : ($extractImages ? 'Envío PDF/DOCX a MinerU por URL firmada' : 'Envío PDF/DOCX a MinerU'),
                'request_payload' => ['filename' => $originalName, 'size_bytes' => $sizeBytes, 'model_version' => $modelVersion, 'chunks' => $tasks],
                'response_payload' => ['tasks' => $tasks],
                'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
                'status' => 'succeeded',
            ]);

            return [
                'parse_job' => $parseJob,
                'parse_options' => json_encode([
                    'provider' => 'mineru',
                    'tier' => $modelVersion,
                    'extract_images' => $extractImages,
                    'original_name' => $originalName,
                    'pending_path' => $storagePath,
                    ...($isMulti ? ['tasks' => $tasks] : []),
                ], JSON_THROW_ON_ERROR),
            ];
        }

        $batchRes = $this->mineru->send(new CreateBatchUploadRequest(
            filename: $originalName,
            modelVersion: $modelVersion,
            language: $language,
        ));

        if (($batchRes->json('code') ?? -1) !== 0) {
            throw new \RuntimeException('MinerU rechazó la subida: '.(string) ($batchRes->json('msg') ?? 'error'));
        }
        $batchId = (string) ($batchRes->json('data.batch_id') ?? '');
        $uploadUrl = (string) ($batchRes->json('data.file_urls.0') ?? '');
        if ($batchId === '' || $uploadUrl === '') {
            throw new \RuntimeException('MinerU no devolvió batch_id o URL de subida.');
        }

        $stream = Storage::disk('local')->readStream($storagePath);
        if (! is_resource($stream)) {
            throw new \RuntimeException('No se pudo leer el archivo pendiente de subida.');
        }
        try {
            $this->sendSolo(new UploadPresignedFileRequest($uploadUrl, $stream));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        Storage::disk('local')->delete($storagePath);

        $this->usageLogger->record([
            'institution_id' => $options['institution_id'] ?? null,
            'group_id' => $options['group_id'] ?? null,
            'user_id' => $options['user_id'] ?? null,
            'material_id' => $materialId,
            'provider' => 'mineru',
            'model' => $modelVersion,
            'extracted_type' => $extractImages ? 'Subida PDF/DOCX a MinerU con figuras' : 'Subida PDF/DOCX a MinerU',
            'request_payload' => ['filename' => $originalName, 'size_bytes' => $sizeBytes, 'model_version' => $modelVersion],
            'response_payload' => ['batch_id' => $batchId],
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'status' => 'succeeded',
        ]);

        return [
            'parse_job' => $batchId,
            'parse_options' => json_encode([
                'provider' => 'mineru',
                'tier' => $modelVersion,
                'extract_images' => $extractImages,
                'original_name' => $originalName,
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param  array{tier?: string, extract_images?: bool, group_id?: int|null}  $options
     * @return array<string, mixed>
     */
    public function upload(UploadedFile $file, array $options = []): array
    {
        if (! $file->isValid() || $file->getSize() > 150 * 1024 * 1024
            || ! in_array($file->getMimeType(), ['text/plain', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true)) {
            throw new \InvalidArgumentException('Archivo inválido');
        }

        if ($file->getMimeType() === 'text/plain') {
            return [
                'body' => '',
                'document' => (string) $file->getContent(),
                'parse_job' => null,
                'parse_options' => json_encode([
                    'tier' => 'local_txt',
                    'extract_images' => false,
                    'original_name' => $file->getClientOriginalName(),
                ], JSON_THROW_ON_ERROR),
            ];
        }

        $modelVersion = strtolower((string) ($options['tier'] ?? config('exam.mineru_model', 'vlm'))) === 'pipeline' ? 'pipeline' : 'vlm';
        $extractImages = (bool) ($options['extract_images'] ?? true);
        $language = (string) config('exam.mineru_language', 'latin');

        $startedAt = hrtime(true);
        $batchRes = $this->mineru->send(new CreateBatchUploadRequest(
            filename: $file->getClientOriginalName(),
            modelVersion: $modelVersion,
            language: $language,
        ));

        if (($batchRes->json('code') ?? -1) !== 0) {
            throw new \RuntimeException('MinerU rechazó la subida: '.(string) ($batchRes->json('msg') ?? 'error'));
        }
        $batchId = (string) ($batchRes->json('data.batch_id') ?? '');
        $uploadUrl = (string) ($batchRes->json('data.file_urls.0') ?? '');
        if ($batchId === '' || $uploadUrl === '') {
            throw new \RuntimeException('MinerU no devolvió batch_id o URL de subida.');
        }

        $realPath = $file->getRealPath();
        $stream = $realPath && is_readable($realPath) ? fopen($realPath, 'rb') : null;
        try {
            $payload = $stream !== false && $stream !== null ? $stream : $file->getContent();
            $this->sendSolo(new UploadPresignedFileRequest($uploadUrl, $payload));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->usageLogger->record([
            'group_id' => $options['group_id'] ?? null,
            'provider' => 'mineru',
            'model' => $modelVersion,
            'extracted_type' => $extractImages ? 'Subida PDF/DOCX a MinerU con figuras' : 'Subida PDF/DOCX a MinerU',
            'request_payload' => ['filename' => $file->getClientOriginalName(), 'size_bytes' => $file->getSize(), 'model_version' => $modelVersion],
            'response_payload' => ['batch_id' => $batchId],
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'status' => 'succeeded',
        ]);

        return [
            'body' => '',
            'parse_job' => $batchId,
            'parse_options' => json_encode([
                'provider' => 'mineru',
                'tier' => $modelVersion,
                'extract_images' => $extractImages,
                'original_name' => $file->getClientOriginalName(),
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function result(string $job, ?object $material = null): ?array
    {
        $materialId = $material ? (int) $material->id : 0;
        $lock = $materialId > 0 && DB::connection()->getDriverName() === 'pgsql';
        if ($lock && ! DB::selectOne('select pg_try_advisory_lock(?) as acquired', [$materialId])->acquired) {
            return null;
        }

        try {
            return $this->fetchAndIndex($job, $material);
        } finally {
            if ($lock) {
                DB::selectOne('select pg_advisory_unlock(?)', [$materialId]);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchAndIndex(string $job, ?object $material): ?array
    {
        $startedAt = hrtime(true);
        $options = $material && ! empty($material->parse_options)
            ? (json_decode((string) $material->parse_options, true) ?: [])
            : [];
        $extractImages = (bool) ($options['extract_images'] ?? ($material !== null));
        $modelVersion = (string) ($options['tier'] ?? 'vlm');

        $chunkJobs = [];
        if (str_starts_with($job, 'tasks:') && is_array($options['tasks'] ?? null) && $options['tasks'] !== []) {
            foreach ($options['tasks'] as $taskSpec) {
                if (! is_array($taskSpec) || empty($taskSpec['task_id'])) {
                    continue;
                }
                $res = $this->mineru->send(new GetTaskResultRequest((string) $taskSpec['task_id']));
                if (($res->json('code') ?? -1) !== 0) {
                    throw new \RuntimeException('MinerU error: '.(string) ($res->json('msg') ?? 'error'));
                }
                $entry = $res->json('data');
                if (! is_array($entry)) {
                    return null;
                }
                $state = strtolower((string) ($entry['state'] ?? ''));
                if (in_array($state, ['waiting-file', 'pending', 'running', 'converting'], true)) {
                    return null;
                }
                if ($state !== 'done') {
                    if (! empty($options['pending_path'])) {
                        Storage::disk('local')->delete((string) $options['pending_path']);
                    }
                    throw new \RuntimeException('MinerU finalizó con estado '.$state.': '.(string) ($entry['err_msg'] ?? ''));
                }
                $zipUrl = (string) ($entry['full_zip_url'] ?? '');
                if ($zipUrl === '') {
                    throw new \RuntimeException('MinerU no devolvió full_zip_url.');
                }
                $chunkJobs[] = ['zip_url' => $zipUrl, 'offset' => max(0, (int) ($taskSpec['offset'] ?? 0))];
            }
        } else {
            $isTask = str_starts_with($job, 'task:');
            $res = $this->mineru->send($isTask ? new GetTaskResultRequest(substr($job, 5)) : new GetBatchResultRequest($job));
            if (($res->json('code') ?? -1) !== 0) {
                throw new \RuntimeException('MinerU error: '.(string) ($res->json('msg') ?? 'error'));
            }
            $entry = $isTask ? $res->json('data') : $res->json('data.extract_result.0');
            if (! is_array($entry)) {
                return null;
            }
            $state = strtolower((string) ($entry['state'] ?? ''));
            if (in_array($state, ['waiting-file', 'pending', 'running', 'converting'], true)) {
                return null;
            }
            if ($state !== 'done') {
                if (! empty($options['pending_path'])) {
                    Storage::disk('local')->delete((string) $options['pending_path']);
                }
                throw new \RuntimeException('MinerU finalizó con estado '.$state.': '.(string) ($entry['err_msg'] ?? ''));
            }
            $zipUrl = (string) ($entry['full_zip_url'] ?? '');
            if ($zipUrl === '') {
                throw new \RuntimeException('MinerU no devolvió full_zip_url.');
            }
            $chunkJobs[] = ['zip_url' => $zipUrl, 'offset' => 0];
        }

        $materialIdForCache = $material ? (int) $material->id : 0;
        $cacheDir = $materialIdForCache > 0 ? "mineru-cache/{$materialIdForCache}" : null;
        $ephemeralZips = [];
        $completedIndexing = false;
        try {
            $validPages = [];
            $zipBundles = [];
            foreach ($chunkJobs as $chunkIdx => $chunkJob) {
                if ($cacheDir !== null) {
                    $cachedRel = "{$cacheDir}/chunk-{$chunkIdx}.zip";
                    if (! Storage::disk('local')->exists($cachedRel) || Storage::disk('local')->size($cachedRel) === 0) {
                        $partRel = "{$cachedRel}.part";
                        Storage::disk('local')->put($partRel, $this->sendSolo(new DownloadZipRequest($chunkJob['zip_url']))->body());
                        $partAbs = Storage::disk('local')->path($partRel);
                        $finalAbs = Storage::disk('local')->path($cachedRel);
                        @rename($partAbs, $finalAbs);
                    }
                    $zipPath = Storage::disk('local')->path($cachedRel);
                } else {
                    $tmpZip = tempnam(sys_get_temp_dir(), 'mineru_');
                    if ($tmpZip === false) {
                        throw new \RuntimeException('No se pudo crear archivo temporal ZIP.');
                    }
                    $ephemeralZips[] = $tmpZip;
                    file_put_contents($tmpZip, $this->sendSolo(new DownloadZipRequest($chunkJob['zip_url']))->body());
                    $zipPath = $tmpZip;
                }

                ['pages' => $chunkPages, 'images' => $zipImages, 'meta' => $imageMeta] = $this->parseZip($zipPath);
                $offset = $chunkJob['offset'];
                if ($offset > 0 && $chunkPages !== []) {
                    $minPage = min(array_column($chunkPages, 'page'));
                    if ($minPage <= $offset) {
                        foreach ($chunkPages as &$pg) {
                            $pg['page'] += $offset;
                        }
                        unset($pg);
                        foreach ($imageMeta as &$im) {
                            $im['page'] += $offset;
                        }
                        unset($im);
                    }
                }
                foreach ($chunkPages as $pg) {
                    $validPages[$pg['page']] = $pg;
                }
                if ($zipImages !== []) {
                    $zipBundles[] = ['path' => $zipPath, 'images' => $zipImages, 'meta' => $imageMeta];
                }
            }

            ksort($validPages);
            $validPages = array_values($validPages);
            if ($validPages === []) {
                throw new \RuntimeException('MinerU no devolvió contenido extraíble.');
            }

            $combinedMarkdown = implode("\n\n", array_column($validPages, 'markdown'));
            if ($material === null) {
                $completedIndexing = true;

                return ['document' => $combinedMarkdown];
            }

            $materialId = (int) $material->id;
            $referencedImages = $this->extractReferencedImages($validPages);
            $savedImagesCount = 0;
            $onReady = function () use ($extractImages, $materialId, $zipBundles, $referencedImages, &$savedImagesCount): void {
                if ($extractImages && $zipBundles !== []) {
                    $savedImagesCount = $this->storeZipBundlesImages($materialId, $zipBundles, $referencedImages);
                }
            };

            $indexStats = $this->indexer->indexPages($materialId, $validPages, microtime(true) + 90, $onReady);
            if ($indexStats === null) {
                return null;
            }
            $completedIndexing = true;
        } finally {
            foreach ($ephemeralZips as $tmpZip) {
                @unlink($tmpZip);
            }
            if ($completedIndexing && $cacheDir !== null) {
                Storage::disk('local')->deleteDirectory($cacheDir);
            }
        }

        $estimatedTokens = max(1, (int) ceil(mb_strlen($combinedMarkdown) / 4));
        $this->usageLogger->record([
            'institution_id' => $material->institution_id ?? null,
            'group_id' => $material->group_id ?? null,
            'user_id' => $material->user_id ?? null,
            'material_id' => $materialId,
            'provider' => 'mineru',
            'model' => $modelVersion,
            'extracted_type' => $savedImagesCount > 0
                ? "Extracción MinerU ({$indexStats['page_count']} págs. + {$savedImagesCount} figuras)"
                : "Extracción MinerU ({$indexStats['page_count']} págs.)",
            'request_payload' => ['batch_id' => $job, 'model_version' => $modelVersion],
            'response_payload' => [
                'pages_ok' => count($validPages),
                'sections_indexed' => $indexStats['sections_count'],
                'chunks_indexed' => $indexStats['chunks_count'],
                'images_extracted' => $savedImagesCount,
                'markdown_preview' => mb_substr($combinedMarkdown, 0, 1500),
            ],
            'prompt_tokens' => 0,
            'completion_tokens' => $estimatedTokens,
            'total_tokens' => $estimatedTokens,
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'status' => 'succeeded',
        ]);

        if (! empty($options['pending_path'])) {
            Storage::disk('local')->delete((string) $options['pending_path']);
            unset($options['pending_path']);
        }

        return [
            'document' => mb_substr($combinedMarkdown, 0, 64000),
            'page_count' => $indexStats['page_count'],
            'images_count' => $savedImagesCount,
            'parse_options' => json_encode([
                ...$options,
                'provider' => 'mineru',
                'tier' => $modelVersion,
                'total_pages' => count($validPages),
                'sections_count' => $indexStats['sections_count'],
                'chunks_count' => $indexStats['chunks_count'],
                'images_count' => $savedImagesCount,
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return array{pages: list<array{page: int, markdown: string, header: string, footer: string}>, images: array<string, string>, meta: array<string, array{page: int, caption: string}>}
     */
    private function parseZip(string $zipPath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('No se pudo abrir el ZIP de MinerU.');
        }

        try {
            $contentJson = $fallbackMd = null;
            $images = $meta = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $lower = strtolower($name);
                if ($name === '' || str_ends_with($name, '/') || str_contains($name, '__MACOSX/')) {
                    continue;
                }
                if (str_ends_with($lower, '_content_list.json') || basename($lower) === 'content_list.json') {
                    $contentJson = $zip->getFromIndex($i);
                } elseif (str_ends_with($lower, '.md') && ($fallbackMd === null || basename($lower) === 'full.md')) {
                    $fallbackMd = $zip->getFromIndex($i);
                } elseif (preg_match('#(?:^|/)images/([^/]+\.(?:png|jpe?g|webp|gif))$#i', $name, $m)) {
                    $images[$m[1]] = $name;
                }
            }

            $blocks = is_string($contentJson) ? json_decode($contentJson, true) : null;
            if (is_array($blocks) && $blocks !== []) {
                return ['pages' => $this->buildPages($blocks, $meta), 'images' => $images, 'meta' => $meta];
            }
            $md = is_string($fallbackMd) ? trim($fallbackMd) : '';

            return ['pages' => $md !== '' ? [['page' => 1, 'markdown' => $md, 'header' => '', 'footer' => '']] : [], 'images' => $images, 'meta' => $meta];
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<int, mixed>  $blocks
     * @param  array<string, array{page: int, caption: string}>  $meta
     * @return list<array{page: int, markdown: string, header: string, footer: string}>
     */
    private function buildPages(array $blocks, array &$meta): array
    {
        $byPage = [];
        foreach ($blocks as $b) {
            if (! is_array($b)) {
                continue;
            }
            $p = max(1, ((int) ($b['page_idx'] ?? 0)) + 1);
            $byPage[$p] ??= ['blocks' => [], 'header' => '', 'footer' => ''];
            $type = strtolower((string) ($b['type'] ?? 'text'));

            if ($type === 'discarded') {
                $txt = trim((string) ($b['text'] ?? ''));
                if ($txt !== '' && preg_match('/^[1-9][0-9]{0,4}$/D', $txt)) {
                    $byPage[$p]['footer'] = $txt;
                }
                continue;
            }

            $line = match ($type) {
                'image' => $this->formatImageBlock($b, $p, $meta),
                'table' => $this->formatTableBlock($b, $p, $meta),
                default => $this->formatTextBlock($b),
            };
            if ($line !== '') {
                $byPage[$p]['blocks'][] = $line;
            }
        }

        ksort($byPage);
        $pages = [];
        foreach ($byPage as $p => $bucket) {
            $md = trim(implode("\n\n", $bucket['blocks']));
            if ($md !== '') {
                $pages[] = ['page' => $p, 'markdown' => $md, 'header' => $bucket['header'], 'footer' => $bucket['footer']];
            }
        }

        return $pages;
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<string, array{page: int, caption: string}>  $meta
     */
    private function formatImageBlock(array $block, int $page, array &$meta): string
    {
        $caption = $this->joinText($block['image_caption'] ?? $block['img_caption'] ?? null);
        $imgPath = trim((string) ($block['img_path'] ?? ''));
        if ($imgPath === '') {
            return $caption;
        }
        $base = basename($imgPath);
        $alt = $caption !== '' ? $caption : "Figura página {$page}";
        $meta[$base] = ['page' => $page, 'caption' => $alt];
        $safeAlt = str_replace(["\r", "\n", '[', ']'], [' ', ' ', '(', ')'], $alt);

        return $caption !== '' ? "![{$safeAlt}](images/{$base})\n\n*{$caption}*" : "![{$safeAlt}](images/{$base})";
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  array<string, array{page: int, caption: string}>  $meta
     */
    private function formatTableBlock(array $block, int $page, array &$meta): string
    {
        $body = trim((string) ($block['table_body'] ?? $block['text'] ?? ''));
        if ($body !== '' && preg_match_all('/<img\b[^>]*\bsrc=["\']([^"\']+)["\']/iu', $body, $matches)) {
            foreach ($matches[1] as $src) {
                $base = basename(trim($src));
                if ($base !== '' && ! isset($meta[$base])) {
                    $meta[$base] = ['page' => $page, 'caption' => "Figura página {$page}"];
                }
            }
        }

        return trim(implode("\n\n", array_filter([
            $this->joinText($block['table_caption'] ?? null),
            $body,
            $this->joinText($block['table_footnote'] ?? null),
        ])));
    }

    /**
     * @param  list<array{page: int, markdown: string, header: string, footer: string}>  $pages
     * @return array<string, true>
     */
    private function extractReferencedImages(array $pages): array
    {
        $refs = [];
        foreach ($pages as $page) {
            $md = (string) ($page['markdown'] ?? '');
            if ($md === '') {
                continue;
            }
            if (preg_match_all('/(?:!\[[^\]]*\]\(|<img\b[^>]*\bsrc=["\'])([^)"\'\s]+)/iu', $md, $matches)) {
                foreach ($matches[1] as $src) {
                    $base = strtolower(basename(trim($src)));
                    if ($base !== '') {
                        $refs[$base] = true;
                    }
                }
            }
        }

        return $refs;
    }

    /**
     * @param  array<string, mixed>  $block
     */
    private function formatTextBlock(array $block): string
    {
        $text = trim((string) ($block['text'] ?? $block['code_body'] ?? ''));
        if ($text === '') {
            return '';
        }
        $level = (int) ($block['text_level'] ?? 0);

        return $level >= 1 ? str_repeat('#', min(6, $level)).' '.$text : $text;
    }

    private function joinText(mixed $val): string
    {
        return is_array($val)
            ? trim(implode(' ', array_filter(array_map(fn ($v): string => trim((string) $v), $val))))
            : trim((string) ($val ?? ''));
    }

    /**
     * @param  list<array{path: string, images: array<string, string>, meta: array<string, array{page: int, caption: string}>}>  $bundles
     * @param  array<string, true>  $referencedImages
     */
    private function storeZipBundlesImages(int $materialId, array $bundles, array $referencedImages = []): int
    {
        DB::table('book_images')->where('material_id', $materialId)->delete();
        $saved = $idx = 0;
        $seen = [];

        foreach ($bundles as $bundle) {
            $zip = new \ZipArchive();
            if ($zip->open($bundle['path']) !== true) {
                continue;
            }
            try {
                $meta = $bundle['meta'];
                $entries = $bundle['images'];
                uksort($entries, fn (string $a, string $b): int => ($meta[$a]['page'] ?? PHP_INT_MAX) <=> ($meta[$b]['page'] ?? PHP_INT_MAX));

                foreach ($entries as $base => $entryName) {
                    if ($saved >= self::MAX_IMAGES_PER_BOOK) {
                        break 2;
                    }
                    $lowerBase = strtolower($base);
                    if (isset($seen[$lowerBase])) {
                        continue;
                    }
                    if ($referencedImages !== [] && ! isset($referencedImages[$lowerBase])) {
                        continue;
                    }
                    $bytes = $zip->getFromName($entryName);
                    if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 15_000_000) {
                        continue;
                    }
                    $seen[$lowerBase] = true;
                    $page = $meta[$base]['page'] ?? 1;
                    $caption = $meta[$base]['caption'] ?? "Figura página {$page}";
                    $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
                    $ext = in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true) ? $ext : 'png';
                    $mime = in_array($ext, ['jpg', 'jpeg'], true) ? 'image/jpeg' : "image/{$ext}";
                    $safe = Str::slug(pathinfo($base, PATHINFO_FILENAME)) ?: ('img-'.($idx + 1));
                    $storagePath = "book-images/{$materialId}/p{$page}-{$idx}-{$safe}.{$ext}";
                    Storage::disk('local')->put($storagePath, $bytes);

                    DB::table('book_images')->insert([
                        'material_id' => $materialId,
                        'section_id' => null,
                        'page_number' => $page,
                        'filename' => mb_substr($base, 0, 250),
                        'storage_path' => $storagePath,
                        'mime_type' => $mime,
                        'size_bytes' => strlen($bytes),
                        'caption' => mb_substr($caption, 0, 500),
                        'created_at' => now(),
                    ]);
                    $saved++;
                    $idx++;
                }
            } finally {
                $zip->close();
            }
        }

        return $saved;
    }
}
