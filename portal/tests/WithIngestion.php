<?php

namespace Tests;

use App\Services\IngestionClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Ingestion\Api;
use Ingestion\Mineru\DownloadZipRequest;
use Ingestion\Mineru\GetBatchResultRequest;
use Ingestion\Mineru\MineruConnector;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

trait WithIngestion
{
    // Share the test's SQLite transaction and HTTP fakes across the service boundary.
    protected function setUpWithIngestion(): void
    {
        foreach ([
            'Mineru/MineruConnector',
            'Mineru/CreateBatchUploadRequest',
            'Mineru/GetBatchResultRequest',
            'Mineru/UploadPresignedFileRequest',
            'Mineru/DownloadZipRequest',
            'Api',
            'Documents',
            'BookIndexer',
            'PageInterpreter',
        ] as $class) {
            require_once dirname(__DIR__, 2)."/ingestion/src/{$class}.php";
        }
        $this->fakePageDecisions([['continue', '']]);
        $this->app->instance(MineruConnector::class, new MineruConnector('mineru-test-key'));
        $this->app->instance(IngestionClient::class, new class extends IngestionClient {
            protected function send(string $operation, array $data, ?TemporaryUploadedFile $file): array
            {
                $api = new Api(
                    DB::connection(),
                    Http::getFacadeRoot(),
                    'mineru-test-key',
                    Storage::disk('local')->path(''),
                    app(\Ingestion\PageInterpreter::class),
                    app(MineruConnector::class),
                );

                return $api->handle($operation, $data, $file);
            }
        });
    }

    protected function fakeMineruZip(string $zipBytes): void
    {
        $mock = new MockClient([
            GetBatchResultRequest::class => MockResponse::make([
                'code' => 0,
                'data' => ['extract_result' => [['state' => 'done', 'full_zip_url' => 'https://cdn.mineru.test/result.zip']]],
            ]),
            DownloadZipRequest::class => MockResponse::make($zipBytes, 200, ['Content-Type' => 'application/zip']),
        ]);
        $this->app->instance(MineruConnector::class, (new MineruConnector('mineru-test-key'))->withMockClient($mock));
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
