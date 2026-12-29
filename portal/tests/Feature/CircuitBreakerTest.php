<?php

namespace Tests\Feature;

use App\Http\Integrations\Mineru\MineruConnector;
use App\Infrastructure\Http\CircuitBreaker;
use App\Infrastructure\Http\CircuitOpen;
use App\Practice\Application\IdentityUnavailable;
use App\Practice\Application\VerifyIdentity;
use App\Services\DocumentIngestion;
use App\Services\PageInterpreter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Tests\TestCase;

class CircuitBreakerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['circuits.store' => 'database', 'exam.ecuador_key' => 'fake']);
        Http::preventStrayRequests();
    }

    private function assertBlocked(string $provider): void
    {
        try {
            (new CircuitBreaker)->execute($provider, fn () => $this->fail('Unexpected external call'));
            $this->fail('Expected open circuit');
        } catch (CircuitOpen) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_identity_recovers_after_five_failures_without_calling_during_cooldown(): void
    {
        $id = '0123456789';
        Http::fake(['*' => Http::sequence()->pushStatus(503)->pushStatus(408)->pushStatus(429)
            ->pushStatus(500)->pushStatus(502)->push(['data' => ['id' => $id, 'full_name' => 'Ana']])]);
        for ($i = 0; $i < 6; $i++) {
            try {
                app(VerifyIdentity::class)->execute($id);
                $this->fail('Expected unavailable');
            } catch (IdentityUnavailable) {
                $this->addToAssertionCount(1);
            }
        }
        Http::assertSentCount(5);
        $this->travel(59)->seconds();
        $this->assertBlocked('ecuador');
        $this->travel(1)->seconds();
        $this->assertSame('Ana', app(VerifyIdentity::class)->execute($id));
        Http::assertSentCount(6);
    }

    public function test_stale_success_does_not_close_circuit_and_only_one_probe_runs(): void
    {
        config(['circuits.threshold' => 1]);
        $breaker = new CircuitBreaker;
        $breaker->execute('mineru', function () use ($breaker) {
            try {
                $breaker->execute('mineru', fn () => throw new ConnectionException);
            } catch (ConnectionException) {
                return 'late';
            }
        });
        $this->assertBlocked('mineru');
        $this->assertSame('ok', $breaker->execute('gemini', fn () => 'ok'));
        $this->travel(60)->seconds();
        try {
            $breaker->execute('mineru', function (bool $probe) {
                $this->assertTrue($probe);
                $this->assertBlocked('mineru');
                throw new ConnectionException;
            });
        } catch (ConnectionException) {
            $this->assertBlocked('mineru');
        }
        $this->travel(60)->seconds();
        $this->assertTrue($breaker->execute('mineru', fn ($probe) => $probe));
        $this->assertFalse($breaker->execute('mineru', fn ($probe) => $probe));
    }

    public function test_client_errors_do_not_trip_and_success_resets_counter(): void
    {
        config(['circuits.threshold' => 2]);
        Http::fake(['*' => Http::sequence()->pushStatus(404)->pushStatus(422)->pushStatus(500)
            ->pushStatus(200)->pushStatus(500)->pushStatus(503)]);
        foreach ([404, 422, 500, 200, 500, 503] as $status) {
            $response = (new CircuitBreaker)->execute('test', fn () => Http::get('https://test.invalid'));
            $this->assertSame($status, $response->status());
        }
        $this->assertBlocked('test');
    }

    public function test_recovering_gemini_pool_sends_only_one_page_on_failed_probe(): void
    {
        config(['circuits.threshold' => 1]);
        Http::fake(['*' => Http::response([], 503)]);
        (new CircuitBreaker)->execute('gemini', fn () => Http::get('https://test.invalid'));
        $this->travel(60)->seconds();
        $pages = new PageInterpreter(Http::getFacadeRoot(), 'test', 'test');
        try {
            $pages->interpretBatch([
                ['page' => 1, 'lines' => ['one'], 'context' => []],
                ['page' => 2, 'lines' => ['two'], 'context' => []],
            ]);
            $this->fail('Expected rejected retry');
        } catch (CircuitOpen) {
            Http::assertSentCount(2);
        }
    }

    public function test_mineru_probe_does_not_retry_inside_connector(): void
    {
        config(['circuits.threshold' => 1]);
        Http::fake(['*' => Http::response([], 503)]);
        (new CircuitBreaker)->execute('mineru', fn () => Http::get('https://test.invalid'));
        $this->travel(60)->seconds();
        $mock = new MockClient([MockResponse::make([], 503), MockResponse::make(['code' => 0])]);
        $this->app->instance(MineruConnector::class, (new MineruConnector('test'))->withMockClient($mock));
        try {
            app(DocumentIngestion::class)->result('batch-test');
            $this->fail('Expected failed probe');
        } catch (RequestException $error) {
            $this->assertSame(503, $error->getResponse()->status());
            $this->assertBlocked('mineru');
        }
    }
}
