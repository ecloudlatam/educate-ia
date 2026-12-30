<?php

namespace App\Questions\Application;

use App\Questions\Application\Ports\GenerationQueue;

final readonly class QueueQuestionnaire
{
    public function __construct(private GenerationQueue $queue) {}

    public function execute(array $config): bool
    {
        $sections = array_unique(array_map('intval', $config['section_ids'] ?? []));
        sort($sections);
        $config['section_ids'] = $sections;
        $config['title'] = trim($config['title']);

        return $this->queue->enqueue($config);
    }

    public function recent(int $institutionId, int $userId): ?object
    {
        return $this->queue->recent($institutionId, $userId);
    }
}
