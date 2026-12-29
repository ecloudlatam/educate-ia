<?php

namespace App\Questions\Application;

final readonly class GenerationRequest
{
    public function __construct(public object $source, public array $slice, public array $sectionTitles,
        public string $contextExcerpt, public array $selectedTypes, public int $perType, public array $questionsByType,
        public string $usageMode, public ?int $groupId, public array $config) {}
}
