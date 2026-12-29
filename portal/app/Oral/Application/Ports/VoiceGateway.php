<?php

namespace App\Oral\Application\Ports;

interface VoiceGateway
{
    public function configured(): bool;

    public function session(array $payload): array;

    public function transcript(string $id, ?string $binding): ?array;
}
