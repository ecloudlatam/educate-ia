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
        private string $mineruServiceUrl,
        private string $mineruServiceToken,
        private string $storage,
        private BookIndexer $indexer,
    ) {}

    private function mineru(int $timeout = 120): PendingRequest
    {
        if ($this->mineruServiceUrl === '') {
            throw new \RuntimeException('Falta configurar MINERU_SERVICE_URL en ingesta');
        }

        $req = $this->http->baseUrl(rtrim($this->mineruServiceUrl, '/'))->acceptJson()->timeout($timeout);

        return $this->mineruServiceToken !== '' ? $req->withToken($this->mineruServiceToken) : $req;
    }

    /**
     * @param  array{tier?: string, extract_images?: bool, group_id?: int|null}  $options
     * @return array<string, mixed>
     */
    public function upload(UploadedFile $file, array $options = []): array
    {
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

        $tier = in_array($options['tier'] ?? null, ['flash', 'basic', 'standard', 'advanced'], true)
            ? (string) $options['tier']
            : 'standard';
        $extractImages = (bool) ($options['extract_images'] ?? true);

        $startedAt = hrtime(true);
        $realPath = $file->getRealPath();
        $stream = $realPath && is_readable($realPath) ? fopen($realPath, 'rb') : null;
        try {
            $attachment = $stream !== false && $stream !== null ? $stream : $file->getContent();
            $res = $this->mineru(180)
                ->attach('file', $attachment, $file->getClientOriginalName())
                ->post('parse', ['tier' => $tier, 'extract_images' => $extractImages ? 'true' : 'false'])
                ->throw();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $jobId = (string) ($res->json('job_id') ?? '');
        if ($jobId === '') {
            throw new \RuntimeException('El servicio MinerU no devolvió job_id.');
        }

        $this->usage = [
            'group_id' => $options['group_id'] ?? null,
            'provider' => 'mineru',
            'model' => $tier,
            'extracted_type' => $extractImages ? 'Subida PDF/DOCX a MinerU con figuras' : 'Subida PDF/DOCX a MinerU',
            'request_payload' => ['filename' => $file->getClientOriginalName(), 'size_bytes' => $file->getSize(), 'tier' => $tier],
            'response_payload' => ['job_id' => $jobId, 'short_id' => $res->json('short_id')],
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'status' => 'succeeded',
        ];

        return [
            'body' => '',
            'parse_job' => $jobId,
            'parse_options' => json_encode([
                'provider' => 'mineru',
                'tier' => $tier,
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
        $startedAt = hrtime(true);
        $options = $material && ! empty($material->parse_options)
            ? (json_decode((string) $material->parse_options, true) ?: [])
            : [];
        $extractImages = (bool) ($options['extract_images'] ?? ($material !== null));
        $tier = (string) ($options['tier'] ?? 'standard');

        $res = $this->mineru(180)->get('parse/'.rawurlencode($job))->throw();
        $status = strtolower((string) ($res->json('status') ?? ''));
        if (in_array($status, ['pending', 'running', 'parsing'], true)) {
            return null;
        }
        if ($status !== 'done') {
            $err = trim((string) ($res->json('error') ?? ''));
            throw new \RuntimeException('MinerU finalizó con estado '.$status.($err !== '' ? ': '.$err : ''));
        }

        $validPages = [];
        foreach (is_array($res->json('pages')) ? $res->json('pages') : [] as $idx => $page) {
            if (is_array($page)) {
                $validPages[] = [
                    'page' => max(1, (int) ($page['page'] ?? ($idx + 1))),
                    'markdown' => (string) ($page['markdown'] ?? ''),
                    'header' => (string) ($page['header'] ?? ''),
                    'footer' => (string) ($page['footer'] ?? ''),
                ];
            }
        }
        if ($validPages === []) {
            throw new \RuntimeException('MinerU no devolvió páginas extraídas.');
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
                $savedImagesCount = $this->storeImages($materialId, $imagesList);
            }
        };

        $indexStats = $this->indexer->indexPages($materialId, $validPages, microtime(true) + 90, $onReady);
        if ($indexStats === null) {
            return null;
        }

        $estimatedTokens = max(1, (int) ceil(mb_strlen($combinedMarkdown) / 4));
        $this->usage = [
            'institution_id' => $material->institution_id ?? null,
            'group_id' => $material->group_id ?? null,
            'user_id' => $material->user_id ?? null,
            'material_id' => $materialId,
            'provider' => 'mineru',
            'model' => $tier,
            'extracted_type' => $savedImagesCount > 0
                ? "Extracción MinerU ({$indexStats['page_count']} págs. + {$savedImagesCount} figuras)"
                : "Extracción MinerU ({$indexStats['page_count']} págs.)",
            'request_payload' => ['job_id' => $job, 'tier' => $tier],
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
        ];

        return [
            'document' => mb_substr($combinedMarkdown, 0, 64000),
            'page_count' => $indexStats['page_count'],
            'images_count' => $savedImagesCount,
            'parse_options' => json_encode([
                ...$options,
                'provider' => 'mineru',
                'tier' => $tier,
                'total_pages' => count($validPages),
                'sections_count' => $indexStats['sections_count'],
                'chunks_count' => $indexStats['chunks_count'],
                'images_count' => $savedImagesCount,
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param  array<int, mixed>  $imagesList
     */
    private function storeImages(int $materialId, array $imagesList): int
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
                $imgRes = $this->mineru(30)->get($assetPath);
                $bytes = $imgRes->successful() ? $imgRes->body() : '';
            } catch (\Throwable) {
                continue;
            }
            if ($bytes === '' || strlen($bytes) > 15_000_000) {
                continue;
            }

            $pageNumber = max(1, (int) ($entry['page_number'] ?? 1));
            $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
            if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
                $ext = 'png';
            }
            $mime = (string) ($entry['mime_type'] ?? ($ext === 'jpg' || $ext === 'jpeg' ? 'image/jpeg' : "image/{$ext}"));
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
                'caption' => mb_substr((string) ($entry['caption'] ?? "Figura página {$pageNumber}"), 0, 500),
                'created_at' => new \DateTimeImmutable(),
            ]);
            $saved++;
        }

        return $saved;
    }
}
