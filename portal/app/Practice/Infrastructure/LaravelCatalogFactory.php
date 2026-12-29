<?php

namespace App\Practice\Infrastructure;

use App\Practice\Application\Ports\PracticeCatalog;
use App\Practice\Application\Ports\PracticeCatalogFactory;

final class LaravelCatalogFactory implements PracticeCatalogFactory
{
    public function forUser(object $user): PracticeCatalog
    {
        return new LaravelPracticeCatalog($user);
    }
}
