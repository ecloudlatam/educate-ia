<?php

namespace App\Practice\Application\Ports;

interface PracticeCatalogFactory
{
    public function forUser(object $user): PracticeCatalog;
}
