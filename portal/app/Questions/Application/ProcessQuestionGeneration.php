<?php

namespace App\Questions\Application;

use App\Questions\Application\Ports\GenerationNotifier;
use App\Questions\Application\Ports\GenerationQueue;

final readonly class ProcessQuestionGeneration
{
    public function __construct(
        private GenerationQueue $queue,
        private GenerateQuestionnaire $generator,
        private GenerationNotifier $notifier,
        private Ports\QuestionOutbox $outbox,
    ) {}

    public function execute(int $id, array $config): void
    {
        if (! $this->queue->claim($id, $config)) {
            return;
        }

        $institutionId = (int) $config['institution_id'];
        $userId = (int) $config['user_id'];
        $title = (string) ($config['title'] ?? '');

        $this->notifier->notify($institutionId, $userId, $id, 'running', $title);

        $config['generation_id'] = $id;
        if ($this->outbox->enabled()) {
            $this->outbox->stage($this->generator->prepare($config));

            return;
        }
        $result = $this->generator->execute($config);

        $this->notifier->notify(
            $institutionId,
            $userId,
            $id,
            'completed',
            $title,
            isset($result['material_id']) ? (int) $result['material_id'] : null,
        );
    }

    public function failed(int $id, ?array $config = null): void
    {
        $this->queue->failed($id);

        if ($config !== null && isset($config['institution_id'], $config['user_id'])) {
            $this->notifier->notify(
                (int) $config['institution_id'],
                (int) $config['user_id'],
                $id,
                'failed',
                (string) ($config['title'] ?? ''),
            );
        }
    }
}
