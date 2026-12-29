<?php

namespace App\Practice\Domain;

final readonly class Identity
{
    public function __construct(public string $number, public string $name) {}

    public function matches(string $requested): bool
    {
        return $this->number === $requested && trim($this->name) !== '' && mb_strlen($this->name) <= 255;
    }
}
