<?php

namespace App\Jobs;

use App\Documents\Application\ProcessUpload;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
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

    public function handle(ProcessUpload $uploads): void
    {
        $uploads->execute($this->materialId, $this->storagePath, $this->originalName, [
            'material_id' => $this->materialId,
            'tier' => $this->tier,
            'extract_images' => $this->extractImages,
            'group_id' => $this->groupId,
            'user_id' => $this->userId,
            'institution_id' => $this->institutionId,
        ]);

    }

    public function failed(Throwable $exception): void
    {
        report($exception);
        app(ProcessUpload::class)->failed($this->materialId, $this->storagePath);
    }
}
