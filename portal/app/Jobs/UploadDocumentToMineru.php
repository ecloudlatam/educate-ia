<?php

namespace App\Jobs;

use App\Services\DocumentIngestion;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class UploadDocumentToMineru implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 360;

    /**
     * @var list<int>
     */
    public array $backoff = [15, 60];

    public function __construct(
        public int $materialId,
        public string $storagePath,
        public string $originalName,
        public string $tier = 'vlm',
        public bool $extractImages = true,
        public ?int $groupId = null,
        public ?int $userId = null,
        public ?int $institutionId = null,
    ) {}

    public function handle(DocumentIngestion $ingestion): void
    {
        $material = DB::table('materials')->where('id', $this->materialId)->first();
        if (! $material || $material->parse_job !== DocumentIngestion::QUEUED_UPLOAD_STATE) {
            Storage::disk('local')->delete($this->storagePath);

            return;
        }

        $uploaded = $ingestion->uploadStoredFile($this->storagePath, $this->originalName, [
            'material_id' => $this->materialId,
            'tier' => $this->tier,
            'extract_images' => $this->extractImages,
            'group_id' => $this->groupId,
            'user_id' => $this->userId,
            'institution_id' => $this->institutionId,
        ]);

        DB::table('materials')
            ->where('id', $this->materialId)
            ->where('parse_job', DocumentIngestion::QUEUED_UPLOAD_STATE)
            ->update([
                'parse_job' => $uploaded['parse_job'],
                'parse_options' => $uploaded['parse_options'],
                'updated_at' => now(),
            ]);
    }

    public function failed(Throwable $exception): void
    {
        report($exception);
        Storage::disk('local')->delete($this->storagePath);

        $material = DB::table('materials')->where('id', $this->materialId)->first();
        if (! $material) {
            return;
        }
        $options = json_decode((string) $material->parse_options, true) ?: [];
        unset($options['pending_path']);
        $options['upload_error'] = 'No se pudo subir el documento a MinerU.';

        DB::table('materials')
            ->where('id', $this->materialId)
            ->where('parse_job', DocumentIngestion::QUEUED_UPLOAD_STATE)
            ->update([
                'parse_job' => null,
                'parse_options' => json_encode($options, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
    }
}
