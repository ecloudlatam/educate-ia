<?php

namespace Tests\Feature;

use App\Events\QuestionGenerationUpdated;
use App\Filament\Academic\QuestionGenerator;
use App\Models\User;
use App\Questions\Application\Ports\GenerationNotifier;
use App\Questions\Infrastructure\QuestionStreams;
use App\Questions\Infrastructure\RelayQuestionMessages;
use Filament\Facades\Filament;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

final class QuestionGenerationBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private function createTeacher(int $institutionId, bool $pending = false): User
    {
        $teacher = User::factory()->create([
            'institution_id' => $institutionId,
            'role' => 'teacher',
            'pending_activation' => $pending,
        ]);
        $teacher->assignRole('teacher');

        return $teacher;
    }

    public function test_private_questions_channel_authorizes_only_owning_active_user(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => '123456',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 8080,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');

        $institutionId = DB::table('institutions')->insertGetId(['name' => 'Colegio Norte']);
        $otherInstitutionId = DB::table('institutions')->insertGetId(['name' => 'Colegio Sur']);

        $owner = $this->createTeacher($institutionId);
        $colleague = $this->createTeacher($institutionId);
        $outsider = $this->createTeacher($otherInstitutionId);
        $pending = $this->createTeacher($institutionId, pending: true);

        $channel = "private-questions.{$institutionId}.{$owner->id}";

        $this->actingAs($owner)
            ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel])
            ->assertOk()
            ->assertJsonStructure(['auth']);

        foreach ([$colleague, $outsider] as $unauthorized) {
            $this->actingAs($unauthorized)
                ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel])
                ->assertForbidden();
        }

        $pendingChannel = "private-questions.{$institutionId}.{$pending->id}";
        $this->actingAs($pending)
            ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $pendingChannel])
            ->assertForbidden();
    }

    public function test_question_bus_recovers_publication_and_ignores_duplicate_results(): void
    {
        $url = getenv('EDUCATE_TEST_BUS_URL');
        config(['exam.question_bus_url' => $url ?: 'redis://localhost']);
        Event::fake([QuestionGenerationUpdated::class]);
        config([
            'queue.default' => 'database',
            'exam.internal_token' => 'secret-token',
            'exam.agents_url' => 'http://agents.internal:8000',
        ]);

        $institutionId = DB::table('institutions')->insertGetId(['name' => 'Colegio Echo']);
        $teacher = $this->createTeacher($institutionId);
        $sourceId = DB::table('materials')->insertGetId([
            'institution_id' => $institutionId,
            'user_id' => $teacher->id,
            'kind' => 'questions',
            'usage_mode' => 'source_document',
            'title' => 'Física I',
            'body' => 'La primera ley de la termodinámica establece que la energía se conserva.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('book_chunks')->insert([
            'material_id' => $sourceId,
            'page_number' => 1,
            'position' => 1,
            'content' => 'La primera ley de la termodinámica establece que la energía se conserva.',
        ]);

        Http::fake();
        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));

        Livewire::test(QuestionGenerator::class)->callAction('generateGraph', [
            'usage_mode' => 'virtual_exam',
            'source_material_id' => $sourceId,
            'title' => 'Parcial Echo',
            'oral_count' => 1,
        ])->assertHasNoActionErrors();

        auth()->logout();
        Queue::connection('database')->pop()->fire();

        Http::assertNothingSent();
        $id = DB::table('question_outbox')->sole()->id;
        $this->assertDatabaseHas('question_generations', ['status' => 'running']);
        $relay = RelayQuestionMessages::class;
        if ($url) {
            app($relay)->execute();
            for ($i = 0; $i < 50 && DB::table('question_outbox')->exists(); $i++) {
                usleep(100000);
                app($relay)->execute();
            }
        } else {
            $streams = $this->mock(QuestionStreams::class);
            $message = ['event' => 'questions.generated', 'id' => $id, 'payload' => json_encode(['items' => [['type' => 'open_ended', 'compiled_question' => '¿Qué establece la primera ley?', 'compiled_answer' => 'La energía se conserva.']]])];
            $streams->shouldReceive('receive')->times(3)->andReturn([], [], ['1-0' => $message, '2-0' => $message]);
            $streams->shouldReceive('publish')->once()->andThrow(new \RuntimeException('offline'));
            try {
                app($relay)->execute();
                $this->fail('Expected transport failure');
            } catch (\RuntimeException $e) {
                $this->assertSame('offline', $e->getMessage());
            }
            $this->assertDatabaseHas('question_outbox', ['id' => $id, 'published_at' => null]);
            $streams->shouldReceive('publish')->once()->with($id, \Mockery::type('array'), \Mockery::type('int'));
            $streams->shouldReceive('acknowledge')->twice();
            app($relay)->execute();
            app($relay)->execute();
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('question_outbox', 0);
        $this->assertDatabaseHas('question_generations', ['status' => 'completed']);
        $this->assertSame(1, DB::table('materials')->where('title', 'Parcial Echo')->count());
    }

    public function test_question_generation_broadcasts_running_and_completed_events(): void
    {
        Event::fake([QuestionGenerationUpdated::class]);
        config([
            'queue.default' => 'database',
            'exam.internal_token' => 'secret-token',
            'exam.agents_url' => 'http://agents.internal:8000',
        ]);

        $institutionId = DB::table('institutions')->insertGetId(['name' => 'Colegio Echo']);
        $teacher = $this->createTeacher($institutionId);
        $sourceId = DB::table('materials')->insertGetId([
            'institution_id' => $institutionId,
            'user_id' => $teacher->id,
            'kind' => 'questions',
            'usage_mode' => 'source_document',
            'title' => 'Física I',
            'body' => 'La primera ley de la termodinámica establece que la energía se conserva.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('book_chunks')->insert([
            'material_id' => $sourceId,
            'page_number' => 1,
            'position' => 1,
            'content' => 'La primera ley de la termodinámica establece que la energía se conserva.',
        ]);

        Http::fake([
            'agents.internal:8000/graph/questions' => Http::response([
                'items' => [[
                    'type' => 'open_ended',
                    'compiled_question' => '¿Qué establece la primera ley?',
                    'compiled_answer' => 'La energía se conserva.',
                ]],
                'traces' => [],
                'consumption_logs' => [],
                'total_tokens' => 120,
            ]),
        ]);

        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));

        Livewire::test(QuestionGenerator::class)->callAction('generateGraph', [
            'usage_mode' => 'virtual_exam',
            'source_material_id' => $sourceId,
            'title' => 'Parcial Echo',
            'oral_count' => 1,
        ])->assertHasNoActionErrors();

        auth()->logout();
        Queue::connection('database')->pop()->fire();

        Event::assertDispatched(QuestionGenerationUpdated::class, function (QuestionGenerationUpdated $event) use ($institutionId, $teacher): bool {
            $channels = $event->broadcastOn();

            return $event->status === 'running'
                && $event->title === 'Parcial Echo'
                && $event->institutionId === $institutionId
                && $event->userId === $teacher->id
                && $event->broadcastAs() === 'question.generation.updated'
                && count($channels) === 1
                && $channels[0] instanceof PrivateChannel
                && $channels[0]->name === "private-questions.{$institutionId}.{$teacher->id}";
        });

        $created = DB::table('materials')->where('title', 'Parcial Echo')->sole();

        Event::assertDispatched(QuestionGenerationUpdated::class, function (QuestionGenerationUpdated $event) use ($created): bool {
            return $event->status === 'completed'
                && $event->materialId === (int) $created->id
                && $event->broadcastWith()['material_id'] === (int) $created->id;
        });
    }

    public function test_question_generation_broadcasts_failed_event_when_job_fails(): void
    {
        Event::fake([QuestionGenerationUpdated::class]);
        config(['queue.default' => 'database']);

        $institutionId = DB::table('institutions')->insertGetId(['name' => 'Colegio Fallo']);
        $teacher = $this->createTeacher($institutionId);
        $sourceId = DB::table('materials')->insertGetId([
            'institution_id' => $institutionId,
            'user_id' => $teacher->id,
            'kind' => 'questions',
            'usage_mode' => 'source_document',
            'title' => 'Historia',
            'body' => 'Contenido',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));

        Livewire::test(QuestionGenerator::class)->callAction('generateGraph', [
            'usage_mode' => 'virtual_exam',
            'source_material_id' => $sourceId,
            'title' => 'Parcial Fallido',
            'oral_count' => 1,
        ])->assertHasNoActionErrors();

        $job = Queue::connection('database')->pop();
        $job->fail(new \RuntimeException('Fallo simulado'));

        Event::assertDispatched(QuestionGenerationUpdated::class, function (QuestionGenerationUpdated $event) use ($institutionId, $teacher): bool {
            return $event->status === 'failed'
                && $event->title === 'Parcial Fallido'
                && $event->institutionId === $institutionId
                && $event->userId === $teacher->id;
        });
    }

    public function test_broadcast_notifier_swallows_transport_errors_without_failing_generation(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '999',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 1,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);

        app(GenerationNotifier::class)->notify(1, 2, 3, 'completed', 'Prueba Resiliente', 99);

        $this->assertTrue(true);
    }

    public function test_question_generator_page_reacts_to_echo_event_and_renders_public_reverb_config(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'public-reverb-key',
            'broadcasting.connections.reverb.secret' => 'super-secret-value',
            'broadcasting.connections.reverb.app_id' => '123456',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 8081,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.client.host' => 'portal.test',
            'broadcasting.connections.reverb.client.port' => 443,
            'broadcasting.connections.reverb.client.scheme' => 'https',
        ]);

        $institutionId = DB::table('institutions')->insertGetId(['name' => 'Colegio Livewire']);
        $teacher = $this->createTeacher($institutionId);

        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));

        $response = $this->get('/docente/generador-preguntas');
        $response->assertOk()
            ->assertSee('window.__REVERB__', false)
            ->assertSee('public-reverb-key', false)
            ->assertSee('portal.test', false)
            ->assertDontSee('super-secret-value', false);

        $eventName = "echo-private:questions.{$institutionId}.{$teacher->id},.question.generation.updated";

        Livewire::test(QuestionGenerator::class)
            ->dispatch($eventName, [
                'generation_id' => 10,
                'status' => 'completed',
                'title' => 'Parcial Tiempo Real',
                'material_id' => 55,
            ])
            ->assertNotified('Cuestionario listo · Parcial Tiempo Real');
    }
}
