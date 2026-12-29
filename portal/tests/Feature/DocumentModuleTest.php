<?php

namespace Tests\Feature;

use App\Documents\Application\Ports\DocumentExtractor;
use App\Documents\Domain\ExtractionFailed;
use App\Filament\Academic\Documents;
use App\Jobs\UploadDocumentToMineru;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\WithIngestion;

final class DocumentModuleTest extends TestCase
{
    use RefreshDatabase, WithIngestion;

    private function teacher(): User
    {
        $id = DB::table('institutions')->insertGetId(['name' => 'Escuela']);
        $user = User::factory()->create(['institution_id' => $id, 'role' => 'teacher']);
        $user->assignRole('teacher');
        Filament::setCurrentPanel(Filament::getPanel('teacher'));

        return $user;
    }

    public function test_upload_and_rebuild_plain_text_in_filament(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->fakePageDecisions([['chapter', 'Lengua']]);
        Livewire::actingAs($this->teacher())->test(Documents::class)->callAction('upload', [
            'title' => 'Lectura', 'tier' => 'vlm',
            'file' => UploadedFile::fake()->createWithContent('lectura.txt', 'Contenido de lengua'),
        ])->assertHasNoActionErrors();
        $book = DB::table('materials')->where('title', 'Lectura')->sole();
        $this->assertSame('source_document', $book->usage_mode);
        Livewire::test(Documents::class)->callTableAction('reindexSections', $book->id);
        $this->assertDatabaseHas('book_sections', ['material_id' => $book->id, 'title' => 'Lengua']);
        Queue::assertNotPushed(UploadDocumentToMineru::class);
    }

    public function test_pdf_enqueues_once_from_filament(): void
    {
        Storage::fake('local');
        Queue::fake();
        Livewire::actingAs($this->teacher())->test(Documents::class)->callAction('upload', [
            'title' => 'Libro', 'tier' => 'vlm',
            'file' => UploadedFile::fake()->create('libro.pdf', 12, 'application/pdf'),
        ])->assertHasNoActionErrors();
        Queue::assertPushed(UploadDocumentToMineru::class, 1);
        $this->assertDatabaseHas('materials', ['title' => 'Libro', 'parse_job' => 'queued:upload']);
    }

    public function test_scheduler_keeps_transient_failures_and_finishes_terminal_errors(): void
    {
        $user = $this->teacher();
        foreach (['retry', 'failed', 'done', 'queued:upload'] as $job) {
            DB::table('materials')->insert(['institution_id' => $user->institution_id, 'user_id' => $user->id,
                'kind' => 'questions', 'title' => $job, 'body' => '', 'parse_job' => $job, 'parse_options' => '{}']);
        }
        $fake = $this->createMock(DocumentExtractor::class);
        $fake->expects($this->exactly(3))->method('collect')->willReturnCallback(fn ($job) => match ($job) {
            'retry' => throw new \RuntimeException,
            'failed' => throw new ExtractionFailed('Error definitivo'),
            'done' => ['page_count' => 3],
        });
        $this->app->instance(DocumentExtractor::class, $fake);
        $this->artisan('educa:documents')->assertSuccessful();
        $this->assertDatabaseHas('materials', ['title' => 'retry', 'parse_job' => 'retry']);
        $this->assertDatabaseHas('materials', ['title' => 'done', 'parse_job' => null, 'page_count' => 3]);
        $this->assertDatabaseHas('materials', ['title' => 'failed', 'parse_job' => null]);
    }
}
