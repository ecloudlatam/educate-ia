<?php

namespace Tests\Feature;

use App\Library\Application\DeleteMaterial;
use App\Library\Application\DeletionResult;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeleteMaterialTest extends TestCase
{
    use RefreshDatabase;

    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local')->put('pending/book.pdf', 'test');
        $institution = Institution::create(['name' => 'Escuela']);
        $user = User::forceCreate([
            'name' => 'Rep', 'email' => 'rep@example.com', 'password' => 'Example123!',
            'role' => 'representative', 'pending_activation' => false, 'institution_id' => $institution->id,
        ]);
        $user->assignRole('representative');
        $this->actingAs($user);
        $this->id = DB::table('materials')->insertGetId([
            'institution_id' => $institution->id, 'user_id' => $user->id, 'kind' => 'questions',
            'title' => 'Libro', 'body' => 'Texto', 'usage_mode' => 'source_document',
            'parse_options' => json_encode(['pending_path' => 'pending/book.pdf']),
        ]);
    }

    public function test_linked_plan_protects_material_and_file(): void
    {
        DB::table('study_plans')->insert([
            'institution_id' => auth()->user()->institution_id, 'user_id' => auth()->id(),
            'material_id' => $this->id, 'title' => 'Plan', 'thread_id' => 'test',
        ]);
        $this->assertSame(DeletionResult::LinkedPlans, app(DeleteMaterial::class)->execute($this->id, 'questions'));
        $this->assertDatabaseHas('materials', ['id' => $this->id]);
        $this->assertDatabaseHas('study_plans', ['material_id' => $this->id]);
        Storage::disk('local')->assertExists('pending/book.pdf');
    }

    public function test_delete_once(): void
    {
        $service = app(DeleteMaterial::class);
        $this->assertSame(DeletionResult::Deleted, $service->execute($this->id, 'questions'));
        $this->assertDatabaseMissing('materials', ['id' => $this->id]);
        Storage::disk('local')->assertMissing('pending/book.pdf');
        $this->assertSame(DeletionResult::Unavailable, $service->execute($this->id, 'questions'));
    }

    public function test_other_institution_cannot_delete_files_or_material(): void
    {
        auth()->user()->institution_id = Institution::create(['name' => 'Otra'])->id;
        $this->assertSame(DeletionResult::Unavailable, app(DeleteMaterial::class)->execute($this->id, 'questions'));
        $this->assertDatabaseHas('materials', ['id' => $this->id]);
        Storage::disk('local')->assertExists('pending/book.pdf');
    }
}
