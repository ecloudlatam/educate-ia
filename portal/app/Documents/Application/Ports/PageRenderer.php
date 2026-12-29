<?php

namespace App\Documents\Application\Ports;

interface PageRenderer
{
    public function segments(string $markdown, array $analysis, bool $renderHtml = false, string $query = '', array $imageMap = []): array;
}
