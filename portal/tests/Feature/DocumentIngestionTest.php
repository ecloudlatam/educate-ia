<?php

namespace Tests\Feature;

use App\Http\Integrations\Mineru\MineruConnector;
use App\Http\Integrations\Mineru\Requests\CreateBatchUploadRequest;
use App\Http\Integrations\Mineru\Requests\CreateUrlExtractTaskRequest;
use App\Http\Integrations\Mineru\Requests\DownloadZipRequest;
use App\Http\Integrations\Mineru\Requests\GetBatchResultRequest;
use App\Http\Integrations\Mineru\Requests\GetTaskResultRequest;
use App\Http\Integrations\Mineru\Requests\UploadPresignedFileRequest;
use App\Jobs\UploadDocumentToMineru;
use App\Services\DocumentIngestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Tests\TestCase;
use Tests\WithIngestion;

class DocumentIngestionTest extends TestCase
{
    use RefreshDatabase;
    use WithIngestion;

    public function test_upload_polls_pending_then_indexes_mineru_zip_via_saloon(): void
    {
        Storage::fake('local');
        $this->fakePageDecisions([['chapter', 'Álgebra']]);

        $fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $tmpZip = tempnam(sys_get_temp_dir(), 'mineru_saloon_');
        $zip = new \ZipArchive();
        $zip->open($tmpZip, \ZipArchive::OVERWRITE);
        $zip->addFromString('book_content_list.json', json_encode([
            ['type' => 'text', 'text' => 'Álgebra', 'text_level' => 1, 'page_idx' => 0],
            ['type' => 'image', 'img_path' => 'images/fig1.png', 'image_caption' => ['Gráfica'], 'page_idx' => 0],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $zip->addFromString('images/fig1.png', $fakePng);
        $zip->close();
        $zipBytes = (string) file_get_contents($tmpZip);
        @unlink($tmpZip);

        $putHasContentType = null;
        $polls = 0;
        $mock = new MockClient([
            CreateBatchUploadRequest::class => MockResponse::make([
                'code' => 0, 'msg' => 'ok',
                'data' => ['batch_id' => 'batch-saloon-1', 'file_urls' => ['https://oss.mineru.test/put-1']],
            ]),
            UploadPresignedFileRequest::class => function ($pending) use (&$putHasContentType) {
                $putHasContentType = (string) ($pending->headers()->get('Content-Type') ?? '') !== '';

                return MockResponse::make('', 200);
            },
            GetBatchResultRequest::class => function () use (&$polls) {
                $polls++;

                return $polls === 1
                    ? MockResponse::make(['code' => 0, 'data' => ['extract_result' => [['state' => 'running']]]])
                    : MockResponse::make(['code' => 0, 'data' => ['extract_result' => [['state' => 'done', 'full_zip_url' => 'https://cdn.mineru.test/out.zip']]]]);
            },
            DownloadZipRequest::class => MockResponse::make($zipBytes, 200, ['Content-Type' => 'application/zip']),
        ]);
        $this->app->instance(MineruConnector::class, (new MineruConnector('mineru-test-key'))->withMockClient($mock));

        $pdf = UploadedFile::fake()->createWithContent('libro.pdf', "%PDF-1.4\n%%EOF");
        $upload = app(DocumentIngestion::class)->upload($pdf, ['tier' => 'vlm', 'extract_images' => true]);
        $this->assertFalse($putHasContentType);
        $this->assertSame('batch-saloon-1', $upload['parse_job']);

        $tenant = (int) DB::table('institutions')->insertGetId(['name' => 'Inst']);
        $user = \App\Models\User::factory()->create(['institution_id' => $tenant, 'role' => 'teacher']);
        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $user->id,
            'kind' => 'questions',
            'title' => 'Álgebra',
            'body' => '',
            'parse_job' => $upload['parse_job'],
            'parse_options' => $upload['parse_options'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $material = DB::table('materials')->find($materialId);

        $this->assertNull(app(DocumentIngestion::class)->result('batch-saloon-1', $material));
        $done = app(DocumentIngestion::class)->result('batch-saloon-1', $material);
        $this->assertSame(1, $done['page_count']);
        $this->assertSame(1, $done['images_count']);
        $this->assertDatabaseHas('book_images', ['material_id' => $materialId, 'filename' => 'fig1.png']);
        $this->assertDatabaseHas('book_sections', ['material_id' => $materialId, 'title' => 'Álgebra']);
    }

    public function test_staged_upload_dispatches_job_uploads_async_and_cleans_temp_file(): void
    {
        Storage::fake('local');
        Queue::fake();

        $mock = new MockClient([
            CreateBatchUploadRequest::class => MockResponse::make([
                'code' => 0, 'msg' => 'ok',
                'data' => ['batch_id' => 'batch-async-99', 'file_urls' => ['https://oss.mineru.test/put-99']],
            ]),
            UploadPresignedFileRequest::class => MockResponse::make('', 200),
        ]);
        $this->app->instance(MineruConnector::class, (new MineruConnector('mineru-test-key'))->withMockClient($mock));

        $pdf = UploadedFile::fake()->createWithContent('libro-grande.pdf', "%PDF-1.4\n%%EOF");
        $staged = app(DocumentIngestion::class)->stageUpload($pdf, ['tier' => 'vlm', 'extract_images' => true]);

        $this->assertSame(DocumentIngestion::QUEUED_UPLOAD_STATE, $staged['parse_job']);
        $this->assertTrue(Storage::disk('local')->exists($staged['pending_path']));

        $tenant = (int) DB::table('institutions')->insertGetId(['name' => 'Inst']);
        $user = \App\Models\User::factory()->create(['institution_id' => $tenant, 'role' => 'teacher']);
        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $user->id,
            'kind' => 'questions',
            'title' => 'Libro Grande',
            'body' => '',
            'parse_job' => $staged['parse_job'],
            'parse_options' => $staged['parse_options'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $job = new UploadDocumentToMineru(
            materialId: $materialId,
            storagePath: $staged['pending_path'],
            originalName: $staged['original_name'],
            tier: 'vlm',
            extractImages: true,
            userId: $user->id,
            institutionId: $tenant,
        );
        $job->handle(app(\App\Documents\Application\ProcessUpload::class));

        $this->assertFalse(Storage::disk('local')->exists($staged['pending_path']));
        $this->assertDatabaseHas('materials', ['id' => $materialId, 'parse_job' => 'batch-async-99']);
        $this->assertDatabaseHas('api_consumptions', ['material_id' => $materialId, 'provider' => 'mineru']);
    }

    public function test_public_https_app_uses_signed_url_pull_and_cleans_file_on_completion(): void
    {
        Storage::fake('local');
        config(['app.url' => 'https://educate-ia-production.up.railway.app']);
        $this->fakePageDecisions([['chapter', 'Unidad 1']]);

        $tmpZip = tempnam(sys_get_temp_dir(), 'mineru_url_');
        $zip = new \ZipArchive();
        $zip->open($tmpZip, \ZipArchive::OVERWRITE);
        $zip->addFromString('book_content_list.json', json_encode([
            ['type' => 'text', 'text' => 'Unidad 1', 'text_level' => 1, 'page_idx' => 0],
        ], JSON_THROW_ON_ERROR));
        $zip->close();
        $zipBytes = (string) file_get_contents($tmpZip);
        @unlink($tmpZip);

        $capturedUrl = null;
        $mock = new MockClient([
            CreateUrlExtractTaskRequest::class => function ($pending) use (&$capturedUrl) {
                $capturedUrl = $pending->body()->get('url');

                return MockResponse::make(['code' => 0, 'msg' => 'ok', 'data' => ['task_id' => 'task-url-77']]);
            },
            GetTaskResultRequest::class => MockResponse::make([
                'code' => 0,
                'data' => ['task_id' => 'task-url-77', 'state' => 'done', 'full_zip_url' => 'https://cdn.mineru.test/url.zip'],
            ]),
            DownloadZipRequest::class => MockResponse::make($zipBytes, 200, ['Content-Type' => 'application/zip']),
        ]);
        $this->app->instance(MineruConnector::class, (new MineruConnector('mineru-test-key'))->withMockClient($mock));

        $pdf = UploadedFile::fake()->createWithContent('grande.pdf', "%PDF-1.4\n%%EOF");
        $staged = app(DocumentIngestion::class)->stageUpload($pdf, ['tier' => 'vlm']);

        $tenant = (int) DB::table('institutions')->insertGetId(['name' => 'Inst']);
        $user = \App\Models\User::factory()->create(['institution_id' => $tenant, 'role' => 'teacher']);
        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $user->id,
            'kind' => 'questions',
            'title' => 'Libro URL',
            'body' => '',
            'parse_job' => $staged['parse_job'],
            'parse_options' => $staged['parse_options'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new UploadDocumentToMineru($materialId, $staged['pending_path'], 'grande.pdf', 'vlm', true, null, $user->id, $tenant))
            ->handle(app(\App\Documents\Application\ProcessUpload::class));

        $this->assertNotNull($capturedUrl);
        $this->assertStringContainsString('/mineru/source/'.$materialId.'/', (string) $capturedUrl);
        $this->assertDatabaseHas('materials', ['id' => $materialId, 'parse_job' => 'task:task-url-77']);
        $this->assertTrue(Storage::disk('local')->exists($staged['pending_path']));

        // Unsigned request must be rejected (403); signed URL serves the PDF
        $this->get('/mineru/source/'.$materialId.'/'.basename($staged['pending_path']))->assertForbidden();
        $signedPath = parse_url((string) $capturedUrl, PHP_URL_PATH).'?'.parse_url((string) $capturedUrl, PHP_URL_QUERY);
        $this->get($signedPath)->assertOk();

        $material = DB::table('materials')->find($materialId);
        $done = app(DocumentIngestion::class)->result('task:task-url-77', $material);
        $this->assertSame(1, $done['page_count']);
        $this->assertFalse(Storage::disk('local')->exists($staged['pending_path']));
    }

    public function test_pdfs_over_200_pages_are_split_into_page_ranges_and_merged(): void
    {
        Storage::fake('local');
        config(['app.url' => 'https://educate-ia-production.up.railway.app']);
        $this->fakePageDecisions([['chapter', 'Unidad 1'], ['chapter', 'Unidad 5']]);

        $fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $makeZip = function (array $blocks, string $imgName) use ($fakePng): string {
            $tmp = tempnam(sys_get_temp_dir(), 'mineru_chunk_');
            $zip = new \ZipArchive();
            $zip->open($tmp, \ZipArchive::OVERWRITE);
            $zip->addFromString('book_content_list.json', json_encode($blocks, JSON_THROW_ON_ERROR));
            $zip->addFromString('images/'.$imgName, $fakePng);
            $zip->close();
            $bytes = (string) file_get_contents($tmp);
            @unlink($tmp);

            return $bytes;
        };

        $zip1 = $makeZip([
            ['type' => 'text', 'text' => 'Unidad 1', 'text_level' => 1, 'page_idx' => 0],
            ['type' => 'image', 'img_path' => 'images/c1.png', 'image_caption' => ['Fig 1'], 'page_idx' => 0],
        ], 'c1.png');
        $zip2 = $makeZip([
            ['type' => 'text', 'text' => 'Unidad 5', 'text_level' => 1, 'page_idx' => 0],
            ['type' => 'image', 'img_path' => 'images/c2.png', 'image_caption' => ['Fig 201'], 'page_idx' => 0],
        ], 'c2.png');

        $sentRanges = [];
        $createCalls = 0;
        $mock = new MockClient([
            CreateUrlExtractTaskRequest::class => function ($pending) use (&$sentRanges, &$createCalls) {
                $createCalls++;
                $sentRanges[] = $pending->body()->get('page_ranges');

                return MockResponse::make(['code' => 0, 'msg' => 'ok', 'data' => ['task_id' => 'chunk-task-'.$createCalls]]);
            },
            GetTaskResultRequest::class => function ($pending) {
                $url = $pending->getUri()->getPath();
                $zipUrl = str_ends_with($url, 'chunk-task-1') ? 'https://cdn.mineru.test/c1.zip' : 'https://cdn.mineru.test/c2.zip';

                return MockResponse::make(['code' => 0, 'data' => ['state' => 'done', 'full_zip_url' => $zipUrl]]);
            },
            DownloadZipRequest::class => function ($pending) use ($zip1, $zip2) {
                return MockResponse::make(str_contains((string) $pending->getUri(), 'c1.zip') ? $zip1 : $zip2, 200);
            },
        ]);
        $this->app->instance(MineruConnector::class, (new MineruConnector('mineru-test-key'))->withMockClient($mock));

        // Synthetic 258-page PDF marker for PHP fallback page counter
        $syntheticPdf = "%PDF-1.4\n".str_repeat("1 0 obj << /Type /Page >> endobj\n", 258)."%%EOF";
        $pdf = UploadedFile::fake()->createWithContent('libro-258.pdf', $syntheticPdf);
        $staged = app(DocumentIngestion::class)->stageUpload($pdf, ['tier' => 'vlm']);

        $tenant = (int) DB::table('institutions')->insertGetId(['name' => 'Inst']);
        $user = \App\Models\User::factory()->create(['institution_id' => $tenant, 'role' => 'teacher']);
        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $user->id,
            'kind' => 'questions',
            'title' => 'Libro 258',
            'body' => '',
            'parse_job' => $staged['parse_job'],
            'parse_options' => $staged['parse_options'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new UploadDocumentToMineru($materialId, $staged['pending_path'], 'libro-258.pdf', 'vlm', true, null, $user->id, $tenant))
            ->handle(app(\App\Documents\Application\ProcessUpload::class));

        $this->assertSame(['1-200', '201-258'], $sentRanges);
        $material = DB::table('materials')->find($materialId);
        $this->assertSame('tasks:chunk-task-1', $material->parse_job);

        $done = app(DocumentIngestion::class)->result($material->parse_job, $material);
        $this->assertSame(201, $done['page_count']);
        $this->assertSame(2, $done['images_count']);
        $this->assertDatabaseHas('book_images', ['material_id' => $materialId, 'filename' => 'c1.png', 'page_number' => 1]);
        $this->assertDatabaseHas('book_images', ['material_id' => $materialId, 'filename' => 'c2.png', 'page_number' => 201]);
        $this->assertFalse(Storage::disk('local')->exists($staged['pending_path']));
    }

    public function test_book_indexer_demotes_pedagogical_callouts_and_repeated_rubrics_while_keeping_their_text(): void
    {
        $tenant = (int) DB::table('institutions')->insertGetId(['name' => 'Inst']);
        $user = \App\Models\User::factory()->create(['institution_id' => $tenant, 'role' => 'teacher']);
        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $user->id,
            'kind' => 'questions',
            'title' => 'Libro Infantil',
            'body' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Even if the LLM tags pedagogical callouts or repeated rubrics as "section", BookIndexer demotes them to continue.
        $this->fakePageDecisions([
            ['chapter', 'Unidad 1'],
            ['section', 'Párrafo instructivo'],
            ['section', 'Aprendo'],
            ['section', 'Competencia socioemocional'],
            ['section', 'Rótulo editorial repetido'],
            ['section', 'Rótulo editorial repetido'],
            ['section', 'Rótulo editorial repetido'],
        ]);

        $stats = app(\App\Services\BookIndexer::class)->indexPages($materialId, [
            ['page' => 1, 'markdown' => '# Unidad 1'],
            ['page' => 2, 'markdown' => '## Párrafo instructivo'],
            ['page' => 3, 'markdown' => "## Aprendo\nEl párrafo instructivo ofrece instrucciones claras."],
            ['page' => 4, 'markdown' => "## Competencia socioemocional\nEscuchemos con respeto."],
            ['page' => 5, 'markdown' => "## Rótulo editorial repetido\nNota 1."],
            ['page' => 6, 'markdown' => "## Rótulo editorial repetido\nNota 2."],
            ['page' => 7, 'markdown' => "## Rótulo editorial repetido\nNota 3."],
        ]);

        $this->assertSame(2, $stats['sections_count']);
        $titles = DB::table('book_sections')->where('material_id', $materialId)->orderBy('position')->pluck('title')->all();
        $this->assertSame(['Unidad 1', 'Párrafo instructivo'], $titles);

        $slice = app(\App\Services\BookIndexer::class)->slice($materialId);
        $this->assertStringContainsString('El párrafo instructivo ofrece instrucciones claras.', $slice['text']);
        $this->assertStringContainsString('Escuchemos con respeto.', $slice['text']);
    }

    public function test_mineru_zip_is_cached_per_material_across_pauses_and_cleaned_after_completion(): void
    {
        Storage::fake('local');
        $this->fakePageDecisions([['chapter', 'Unidad 1'], ['section', 'Tema 2']]);

        $tmpZip = tempnam(sys_get_temp_dir(), 'mineru_cache_');
        $zip = new \ZipArchive();
        $zip->open($tmpZip, \ZipArchive::OVERWRITE);
        $zip->addFromString('book_content_list.json', json_encode([
            ['type' => 'text', 'text' => 'Unidad 1', 'text_level' => 1, 'page_idx' => 0],
            ['type' => 'text', 'text' => 'Tema 2', 'text_level' => 2, 'page_idx' => 1],
        ], JSON_THROW_ON_ERROR));
        $zip->close();
        $zipBytes = (string) file_get_contents($tmpZip);
        @unlink($tmpZip);

        $downloads = 0;
        $mock = new MockClient([
            GetTaskResultRequest::class => MockResponse::make([
                'code' => 0,
                'data' => ['state' => 'done', 'full_zip_url' => 'https://cdn.mineru.test/cached.zip'],
            ]),
            DownloadZipRequest::class => function () use (&$downloads, $zipBytes) {
                $downloads++;

                return MockResponse::make($zipBytes, 200);
            },
        ]);
        $this->app->instance(MineruConnector::class, (new MineruConnector('mineru-test-key'))->withMockClient($mock));

        $tenant = (int) DB::table('institutions')->insertGetId(['name' => 'Inst']);
        $user = \App\Models\User::factory()->create(['institution_id' => $tenant, 'role' => 'teacher']);
        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $user->id,
            'kind' => 'questions',
            'title' => 'Libro Cache',
            'body' => '',
            'parse_job' => 'task:task-cache-1',
            'parse_options' => json_encode(['provider' => 'mineru', 'tier' => 'vlm', 'extract_images' => false]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $material = DB::table('materials')->find($materialId);

        $done = app(DocumentIngestion::class)->result('task:task-cache-1', $material);
        $this->assertSame(2, $done['page_count']);
        $this->assertSame(1, $downloads);
        $this->assertFalse(Storage::disk('local')->exists("mineru-cache/{$materialId}/chunk-0.zip"));
    }
}
