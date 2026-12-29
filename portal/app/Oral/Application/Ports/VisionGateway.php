<?php

namespace App\Oral\Application\Ports;

interface VisionGateway
{
    public function session(): array;

    public function verify(string $reference, string $session): array;

    public function presence(string $frame): array;
}
