<?php

namespace Tests\Feature;

use App\Http\Integrations\Mineru\MineruConnector;
use App\Http\Integrations\Mineru\Requests\CreateBatchUploadRequest;
use App\Http\Integrations\Mineru\Requests\DownloadZipRequest;
use App\Http\Integrations\Mineru\Requests\GetBatchResultRequest;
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
        $job->handle(app(DocumentIngestion::class));

        $this->assertFalse(Storage::disk('local')->exists($staged['pending_path']));
        $this->assertDatabaseHas('materials', ['id' => $materialId, 'parse_job' => 'batch-async-99']);
        $this->assertDatabaseHas('api_consumptions', ['material_id' => $materialId, 'provider' => 'mineru']);
    }
}
