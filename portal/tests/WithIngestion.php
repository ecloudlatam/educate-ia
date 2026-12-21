<?php

namespace Tests;

use App\Services\IngestionClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Ingestion\Api;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

trait WithIngestion
{
    // Share the test's SQLite transaction and HTTP fakes across the service boundary.
    protected function setUpWithIngestion(): void
    {
        foreach (['Api', 'Documents', 'BookIndexer', 'PageInterpreter'] as $class) {
            require_once dirname(__DIR__, 2)."/ingestion/src/{$class}.php";
        }
        $this->fakePageDecisions([['continue', '']]);
        $this->app->instance(IngestionClient::class, new class extends IngestionClient {
            protected function send(string $operation, array $data, ?TemporaryUploadedFile $file): array
            {
                $api = new Api(
                    DB::connection(),
                    Http::getFacadeRoot(),
                    'test',
                    Storage::disk('local')->path(''),
                    app(\Ingestion\PageInterpreter::class),
                    (string) config('exam.mineru_key', ''),
                );

                return $api->handle($operation, $data, $file);
            }
        });
    }

    protected function fakePageDecisions(array $decisions): void
    {
        $http = new \Illuminate\Http\Client\Factory();
        $http->preventStrayRequests();
        $sequence = $http->sequence();
        foreach ($decisions as [$action, $title]) {
            $sequence->push(['candidates' => [['content' => ['parts' => [['text' => json_encode([[
                'start' => 1, 'action' => $action, 'title' => $title, 'topic' => 'Ejemplo', 'kind' => 'texto',
            ]])]]]]]]);
        }
        $http->fake(['generativelanguage.googleapis.com/*' => $sequence]);
        $this->app->instance(\Ingestion\PageInterpreter::class, new \Ingestion\PageInterpreter($http, 'test', 'test'));
    }
}
