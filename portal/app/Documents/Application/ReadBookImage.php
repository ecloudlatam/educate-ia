<?php

namespace App\Documents\Application;

final readonly class ReadBookImage
{
    public function __construct(private Ports\ReadingStore $store) {}

    public function execute(int $image): ?array
    {
        return $this->store->image($image);
    }
}
