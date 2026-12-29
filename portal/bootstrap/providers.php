<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\PortalPanelsProvider;

return [
    App\Providers\DocumentServiceProvider::class,
    AppServiceProvider::class,
    PortalPanelsProvider::class,
];
