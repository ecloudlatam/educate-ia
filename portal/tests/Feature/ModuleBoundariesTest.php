<?php

namespace Tests\Feature;

use App\Documents\Application\ProcessUpload;
use App\Models\StudyPlan;
use App\Models\User;
use App\Oral\Application\Ports\VoiceGateway;
use App\Services\StudyPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class ModuleBoundariesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exam.internal_token' => 'fake', 'exam.agents_url' => 'https://agent.test', 'circuits.threshold' => 1]);
        Http::preventStrayRequests();
    }

    private function material(array $attributes): array
    {
        $institution = DB::table('institutions')->insertGetId(['name' => 'Escuela']);
        $user = User::factory()->create(['institution_id' => $institution, 'role' => 'teacher']);
        $id = DB::table('materials')->insertGetId([
            'institution_id' => $institution, 'user_id' => $user->id, 'kind' => 'questions',
            'title' => 'Lectura', 'body' => '', 'usage_mode' => 'source_document', ...$attributes,
        ]);

        return [$user, $id];
    }

    public function test_open_voice_circuit_does_not_block_transcripts(): void
    {
        Http::fake([
            'agent.test/session' => Http::response([], 503),
            'agent.test/transcript/*' => Http::response(['text' => 'Lectura']),
        ]);
        $voice = app(VoiceGateway::class);
        $this->assertSame([], $voice->session([]));
        $this->assertSame([], $voice->session([]));
        $this->assertSame('Lectura', $voice->transcript('abc', 'binding')['text']);
        Http::assertSentCount(2);
    }

    public function test_stale_job_cannot_discard_current_upload(): void
    {
        Storage::fake('local')->put('pending-uploads/new.pdf', 'pdf');
        [, $id] = $this->material(['parse_job' => 'queued:upload', 'parse_options' => json_encode(['pending_path' => 'pending-uploads/new.pdf'])]);
        app(ProcessUpload::class)->failed($id, 'pending-uploads/old.pdf');
        Storage::disk('local')->assertExists('pending-uploads/new.pdf');
        $this->assertDatabaseHas('materials', ['id' => $id, 'parse_job' => 'queued:upload']);
    }

    public function test_planning_failure_does_not_commit_a_partial_turn(): void
    {
        [$user, $id] = $this->material([]);
        $plan = StudyPlan::create(['institution_id' => $user->institution_id, 'user_id' => $user->id,
            'material_id' => $id, 'title' => 'Tema', 'thread_id' => 'fake-thread'])->fresh();
        Http::fake(['agent.test/graph/study-plan/turn' => Http::response(['detail' => 'Agente sin conexión'], 503)]);
        try {
            app(StudyPlanService::class)->sendMessage($plan, $user, 'Primer capítulo');
            $this->fail('Expected failed turn');
        } catch (\RuntimeException $error) {
            $this->assertSame('Agente sin conexión', $error->getMessage());
        }
        $this->assertDatabaseCount('study_plan_messages', 0);
        $this->assertSame(0, $plan->fresh()->version);
        Http::assertSentCount(1);
    }
}
