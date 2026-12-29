<?php

namespace App\Documents\Application\Ports;

interface DocumentFiles
{
    public function stage(IncomingFile $file, array $options): array;

    public function discard(string $path): void;

    public function signedSource(int $id, string $filename): ?string;
}
