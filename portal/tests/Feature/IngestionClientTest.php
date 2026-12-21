<?php

namespace Tests\Feature;

use App\Services\Questionnaire;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IngestionClientTest extends TestCase
{
    public function test_portal_polls_ingestion_with_material_and_job(): void
    {
        config(['exam.ingestion_url' => 'http://ingestion.test:8000', 'exam.ingestion_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['http://ingestion.test:8000/result' => Http::response(['result' => null])]);

        $result = app(Questionnaire::class)->result('book-test', (object) ['id' => 8]);
        $this->assertNull($result);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-token')
            && $request->method() === 'POST' && $request['job'] === 'book-test' && $request['materialId'] === 8);
    }
}
