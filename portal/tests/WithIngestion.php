<?php

namespace Tests;

use App\Http\Integrations\Mineru\MineruConnector;
use App\Http\Integrations\Mineru\Requests\DownloadZipRequest;
use App\Http\Integrations\Mineru\Requests\GetBatchResultRequest;
use App\Services\PageInterpreter;
use Illuminate\Http\Client\Factory;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

trait WithIngestion
{
    protected function setUpWithIngestion(): void
    {
        $this->fakePageDecisions([['continue', '']]);
        $this->app->instance(MineruConnector::class, new MineruConnector('mineru-test-key'));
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
        $http = new Factory();
        $http->preventStrayRequests();
        $sequence = $http->sequence();
        foreach ($decisions as [$action, $title]) {
            $sequence->push(['candidates' => [['content' => ['parts' => [['text' => json_encode([[
                'start' => 1, 'action' => $action, 'title' => $title, 'topic' => 'Ejemplo', 'kind' => 'texto',
            ]])]]]]]]);
        }
        $http->fake(['generativelanguage.googleapis.com/*' => $sequence]);
        $this->app->instance(PageInterpreter::class, new PageInterpreter($http, 'test', 'test'));
    }
}
