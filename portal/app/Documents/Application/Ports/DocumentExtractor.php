<?php

namespace App\Documents\Application\Ports;

interface DocumentExtractor
{
    public function uploadStoredFile(string $storagePath, string $originalName, array $options = []): array;

    /** The callback runs while temporary extraction resources are available. */
    public function collect(string $job, ?object $material, \Closure $index): ?array;
}
