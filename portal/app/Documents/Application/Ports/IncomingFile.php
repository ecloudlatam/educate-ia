<?php

namespace App\Documents\Application\Ports;

interface IncomingFile
{
    public function valid(): bool;

    public function size(): int;

    public function mime(): string;

    public function name(): string;

    public function contents(): string;

    /** @return resource|false */
    public function stream();
}
