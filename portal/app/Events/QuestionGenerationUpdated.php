<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class QuestionGenerationUpdated implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public int $institutionId,
        public int $userId,
        public int $generationId,
        public string $status,
        public string $title,
        public ?int $materialId = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("questions.{$this->institutionId}.{$this->userId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'question.generation.updated';
    }

    /**
     * @return array{generation_id: int, status: string, title: string, material_id: int|null}
     */
    public function broadcastWith(): array
    {
        return [
            'generation_id' => $this->generationId,
            'status' => $this->status,
            'title' => $this->title,
            'material_id' => $this->materialId,
        ];
    }
}
