<?php

namespace App\Providers;

use App\Documents\Application\Ports;
use App\Documents\Infrastructure;
use App\Services\BookReader;
use App\Services\PageInterpreter;
use Illuminate\Support\ServiceProvider;

final class DocumentServiceProvider extends ServiceProvider
{
    public $bindings = [
        Ports\ReadingStore::class => Infrastructure\SqlReadingStore::class,
        Ports\PageRenderer::class => BookReader::class,
        Ports\IndexStore::class => Infrastructure\SqlIndexStore::class,
        Ports\IndexQueries::class => Infrastructure\SqlIndexQueries::class,
        Ports\PageAnalysis::class => PageInterpreter::class,
        Ports\DocumentRecords::class => Infrastructure\SqlDocumentRecords::class,
        Ports\DocumentFiles::class => Infrastructure\LocalDocumentFiles::class,
        Ports\UploadQueue::class => Infrastructure\LaravelUploadQueue::class,
        Ports\DocumentExtractor::class => Infrastructure\MineruExtractor::class,
    ];
}
