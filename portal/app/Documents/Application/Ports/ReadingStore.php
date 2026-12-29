<?php

namespace App\Documents\Application\Ports;

interface ReadingStore
{
    public function book(int $id): ?object;

    public function pages(int $id): array;

    public function sections(int $id): array;

    public function rows(int $id): iterable;

    public function page(int $id, int $number): ?object;

    public function path(int $id, int $page): string;

    public function images(int $id): array;

    /** @return array{bytes: string, mime: string}|null */
    public function image(int $id): ?array;
}
