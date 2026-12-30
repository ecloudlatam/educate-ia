<?php

namespace Tests\Feature;

use App\Filament\Academic\StudyPlans;
use App\Models\Institution;
use App\Models\StudyPlan;
use App\Models\User;
use App\Services\ModulePermissions;
use App\Services\StudyPlanService;
use App\Study\Application\PlanConversation;
use App\Study\Infrastructure\RelayStudyMessages;
use App\Study\Infrastructure\StudyStreams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\WithIngestion;

class StudyPlanFlowTest extends TestCase
{
    use RefreshDatabase;
    use WithIngestion;

    private function studyFixture(): array
    {
        $inst = Institution::create(['name' => 'Instituto ERCA']);
        $rep = new User;
        $rep->forceFill([
            'name' => 'Rep ERCA',
            'email' => 'rep-erca@example.com',
            'password' => 'EducaIA2026!',
            'role' => 'representative',
            'institution_id' => $inst->id,
            'pending_activation' => false,
        ])->save();
        $rep->assignRole('representative');
        ModulePermissions::syncForAcademic($rep, ModulePermissions::all());

        $materialId = DB::table('materials')->insertGetId([
            'institution_id' => $inst->id,
            'user_id' => $rep->id,
            'kind' => 'questions',
            'usage_mode' => 'source_document',
            'title' => 'Biología 10mo',
            'body' => 'Contenido de biología sobre la célula y el ciclo del agua.',
            'document' => 'La célula es la unidad estructural y funcional de los seres vivos. La mitocondria produce ATP.',
            'page_count' => 20,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$rep, $materialId];
    }

    public function test_adaptive_chat_reads_only_requested_chapters_and_preserves_plan(): void
    {
        [$rep,$id] = $this->studyFixture();
        config(['exam.question_bus_url' => '', 'exam.internal_token' => 'test', 'exam.agents_url' => 'http://agents.test']);
        $this->actingAs($rep);
        foreach ([1, 2, 3] as $n) {
            DB::table('book_sections')->insert(['material_id' => $id, 'position' => $n, 'level' => 1, 'page_start' => $n, 'page_end' => $n, 'title' => "Capítulo $n"]);
            DB::table('book_chunks')->insert(['material_id' => $id, 'position' => $n, 'page_number' => $n, 'content' => "Fotosíntesis tema $n"]);
        }
        $plan = StudyPlan::create(['institution_id' => $rep->institution_id, 'user_id' => $rep->id, 'material_id' => $id, 'title' => 'Plan', 'methodology' => 'erca', 'thread_id' => 'test', 'stage' => 'plan_generated', 'version' => 2, 'page_start' => 3, 'page_end' => 3]);
        $calls = [];
        Http::fake(function ($request) use (&$calls) {
            $calls[] = $request->data();

            return Http::response(['assistant_message' => 'Respuesta', 'review_passed' => true, 'plan_updated' => true, 'plan_json' => ['title' => 'Cambio'], 'stage' => 'awaiting_scope']);
        });
        $service = app(StudyPlanService::class);
        $plan = $service->sendMessage($plan->refresh(), $rep, '¿Qué explica el capítulo dos sobre la fotosíntesis?');
        $this->assertSame('single', $calls[0]['retrieval']);
        $this->assertStringContainsString('tema 2', $calls[0]['slice_excerpt']);
        $this->assertStringNotContainsString('tema 3', $calls[0]['slice_excerpt']);
        $plan = $service->sendMessage($plan, $rep, 'Compara la fotosíntesis entre los capítulos 1 y 2');
        $this->assertSame('multi', $calls[1]['retrieval']);
        foreach ([1, 2] as $n) {
            $this->assertStringContainsString("tema $n", $calls[1]['slice_excerpt']);
        }
        $plan = $service->sendMessage($plan, $rep, 'Hazlo más corto');
        $this->assertSame('history', $calls[2]['retrieval']);
        $this->assertSame('', $calls[2]['slice_excerpt']);
        $this->assertSame([], $calls[2]['sections']);
        $plan = $service->sendMessage($plan, $rep, 'Resume el capítulo 99');
        $this->assertStringContainsString('No encontré evidencia', $plan->messages->last()->content);
        $this->assertCount(3, $calls);
        $this->assertSame(2, $plan->version);
        $this->assertSame(3, $plan->page_start);
        $this->assertSame('plan_generated', $plan->stage);
    }

    public function test_review_retries_once_preserving_original_scope_and_hides_failed_draft(): void
    {
        [$rep,$id] = $this->studyFixture();
        config(['exam.question_bus_url' => '', 'exam.internal_token' => 'test', 'exam.agents_url' => 'http://agents.test']);
        $this->actingAs($rep);
        foreach ([1, 2] as $n) {
            DB::table('book_chunks')->insert(['material_id' => $id, 'position' => $n, 'page_number' => $n, 'content' => "Mitocondria $n"]);
        }
        $plan = StudyPlan::create(['institution_id' => $rep->institution_id, 'user_id' => $rep->id, 'material_id' => $id, 'title' => 'Plan', 'methodology' => 'erca', 'thread_id' => 'test', 'stage' => 'awaiting_scope'])->refresh();
        $calls = [];
        Http::fake(function ($request) use (&$calls) {
            $calls[] = $request->data();

            return Http::response(['review_passed' => false, 'assistant_message' => 'Inventado', 'retry_keywords' => 'mitocondria página 2', 'total_tokens' => 12]);
        });
        $plan = app(StudyPlanService::class)->sendMessage($plan, $rep, '¿Qué orgánulo describe la página 1?');
        $this->assertCount(2, $calls);
        $this->assertSame($calls[0]['user_message'], $calls[1]['user_message']);
        $this->assertStringContainsString('Mitocondria 1', $calls[1]['slice_excerpt']);
        $this->assertStringNotContainsString('Mitocondria 2', $calls[1]['slice_excerpt']);
        $this->assertSame(24, $plan->total_tokens);
        $this->assertCount(2, $plan->messages);
        $this->assertStringContainsString('No encontré evidencia', $plan->messages->last()->content);
    }

    public function test_chat_accepts_multiple_images_without_text_and_rejects_invalid_files(): void
    {
        [$rep,$materialId] = $this->studyFixture();
        config(['exam.question_bus_url' => 'redis://localhost']);
        Http::fake();
        $this->actingAs($rep);
        $this->get('/representante/planes-estudio')->assertOk();
        $component = Livewire::test(StudyPlans::class)->callAction('create_plan', ['material_id' => $materialId, 'methodology' => 'erca', 'title' => 'Plan']);
        $plan = StudyPlan::sole();
        $plan->update(['command_id' => null, 'agent_status' => null, 'stage' => 'awaiting_scope', 'command_context' => null]);
        $component->set('chatImages', [UploadedFile::fake()->create('bad.txt', 1, 'text/plain')])->call('sendChatMessage')->assertHasErrors(['chatImages.0']);
        $component->set('chatImages', [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.jpg')])->call('sendChatMessage')->assertHasNoErrors();
        $payload = Crypt::decrypt($plan->fresh()->command_context)['payload'];
        $this->assertCount(2, $payload['chat_images']);
        $this->assertNotEmpty($payload['passages']);
        $this->assertNotEmpty($payload['user_message']);
        Http::assertNothingSent();

        $next = app(PlanConversation::class)->applyTurn(
            (object) $plan->fresh()->attributesToArray(),
            (object) $rep->only(['id', 'institution_id']),
            $payload,
            ['action' => 'fetch_scope', 'page_start' => 1, 'page_end' => 2, 'section_ids' => [], 'total_tokens' => 10],
        );
        $this->assertNotNull($next);
        $this->assertArrayNotHasKey('passages', $next[0]);
        $this->assertTrue($next[0]['resolved_scope']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('tamaño máximo');
        (new StudyStreams)->publish('00000000-0000-4000-8000-000000000001', ['blob' => str_repeat('a', 4200000)], time() + 60);
    }

    public function test_study_bus_handles_overview_and_two_step_scope(): void
    {
        [$rep,$materialId] = $this->studyFixture();
        $url = getenv('EDUCATE_TEST_BUS_URL');
        config(['exam.question_bus_url' => $url ?: 'redis://localhost']);
        Http::fake();
        $this->actingAs($rep);
        $this->get('/representante/planes-estudio')->assertOk();
        $component = Livewire::test(StudyPlans::class)->callAction('create_plan', ['material_id' => $materialId, 'methodology' => 'erca', 'title' => 'Plan']);
        $plan = StudyPlan::sole();
        $this->assertSame('pending', $plan->agent_status);
        $streams = $url ? null : $this->mock(StudyStreams::class);
        $streams?->shouldReceive('publish')->times(4);
        $streams?->shouldReceive('acknowledge')->times(8);
        $relay = app(RelayStudyMessages::class);
        $advance = function (array $payload) use ($plan, $relay, $streams) {
            $id = $plan->command_id;
            $event = ['id' => $id, 'event' => 'study.completed', 'payload' => json_encode(['thread_id' => $plan->thread_id, ...$payload])];
            $streams?->shouldReceive('receive')->twice()->andReturn([], ['1-0' => $event, '2-0' => $event]);
            $relay->execute();
            for ($i = 0; $i < 50 && $plan->command_id === $id; $i++) {
                if (! $streams) {
                    usleep(100000);
                }
                $relay->execute();
                $plan->refresh();
            }
            $this->assertNotSame($id, $plan->command_id);
            $this->assertNotSame('failed', $plan->agent_status);
        };
        $advance(['assistant_message' => 'Hola', 'book_summary' => 'Biología', 'total_tokens' => 120]);
        $this->assertSame('awaiting_scope', $plan->stage);
        $component->set('chatInput', 'Páginas 1 a 5')->call('sendChatMessage');
        $plan->refresh();
        $this->assertNotNull($plan->command_id);
        $component->set('chatInput', 'Otra solicitud')->call('sendChatMessage');
        $this->assertSame($plan->command_id, $plan->fresh()->command_id);
        $advance(['action' => 'fetch_scope', 'page_start' => 1, 'page_end' => 5, 'total_tokens' => 80]);
        $this->assertNotNull($plan->command_id);
        $advance(['action' => 'reply', 'stage' => 'awaiting_summary_approval', 'scope_summary' => 'Resumen', 'assistant_message' => '¿Confirmas?', 'total_tokens' => 140]);
        $this->assertNull($plan->command_id);
        $this->assertSame(340, $plan->total_tokens);
        $this->assertSame(3, $plan->messages()->count());
        $component->set('chatInput', 'Apruebo el resumen')->call('sendChatMessage');
        $plan->refresh();
        $advance(['action' => 'reply', 'stage' => 'plan_generated', 'assistant_message' => 'Plan listo', 'plan_updated' => true, 'plan_json' => ['title' => 'Plan ERCA']]);
        $this->assertSame(1, $plan->version);
        $this->assertSame('Plan ERCA', $plan->plan_json['title']);
        $this->assertSame(5, $plan->messages()->count());
        Http::assertNothingSent();
    }

    public function test_representative_can_create_study_plan_chat_refute_and_generate_erca(): void
    {
        config()->set('exam.agents_url', 'http://agents.test');
        config()->set('exam.internal_token', 'secret-token');

        [$rep,$materialId] = $this->studyFixture();
        Http::fake([
            'http://agents.test/graph/study-plan/overview' => Http::response([
                'thread_id' => 'study-plan-test-thread',
                'stage' => 'awaiting_scope',
                'book_summary' => 'Biología — Estudia la célula y la bioenergética.',
                'assistant_message' => 'Este libro trata de Biología. ¿Qué páginas o unidad deseas planificar?',
                'consumption_logs' => [],
                'total_tokens' => 120,
            ], 200),
            'http://agents.test/graph/study-plan/turn' => Http::sequence()
                ->push([
                    'thread_id' => 'study-plan-test-thread',
                    'action' => 'fetch_scope',
                    'intent' => 'select_scope',
                    'stage' => 'awaiting_scope',
                    'page_start' => 1,
                    'page_end' => 5,
                    'section_ids' => [],
                    'consumption_logs' => [],
                    'total_tokens' => 80,
                ], 200)
                ->push([
                    'thread_id' => 'study-plan-test-thread',
                    'action' => 'reply',
                    'intent' => 'select_scope',
                    'stage' => 'awaiting_summary_approval',
                    'scope_summary' => 'Págs. 1–5 · La célula y la mitocondria.',
                    'assistant_message' => 'Resumen listo. ¿Te parece bien para generar la planificación ERCA?',
                    'consumption_logs' => [],
                    'total_tokens' => 140,
                ], 200)
                ->push([
                    'thread_id' => 'study-plan-test-thread',
                    'action' => 'reply',
                    'intent' => 'approve_summary',
                    'stage' => 'plan_generated',
                    'plan_updated' => true,
                    'plan_json' => [
                        'title' => 'Plan ERCA · La Célula',
                        'methodology' => 'ERCA',
                        'subject_area' => 'Biología',
                        'scope_label' => 'Págs. 1–5',
                        'estimated_duration' => '90 minutos',
                        'learning_objectives' => ['Comprender la función celular.'],
                        'phases' => [
                            ['phase' => 'Experiencia', 'objective' => 'Activar saberes', 'duration_minutes' => 15, 'activities' => ['Caso inicial'], 'resources' => ['Pág. 1'], 'evidence' => 'Notas'],
                            ['phase' => 'Reflexión', 'objective' => 'Analizar', 'duration_minutes' => 15, 'activities' => ['Debate'], 'resources' => ['Pág. 2'], 'evidence' => 'Preguntas'],
                            ['phase' => 'Conceptualización', 'objective' => 'Sintetizar', 'duration_minutes' => 30, 'activities' => ['Esquema'], 'resources' => ['Pág. 3'], 'evidence' => 'Mapa'],
                            ['phase' => 'Aplicación', 'objective' => 'Transferir', 'duration_minutes' => 30, 'activities' => ['Laboratorio'], 'resources' => ['Pág. 5'], 'evidence' => 'Informe'],
                        ],
                        'assessment_strategy' => 'Rúbrica formativa.',
                    ],
                    'assistant_message' => 'Plan ERCA v1 generado. ¿Deseas refutar o ajustar alguna fase?',
                    'consumption_logs' => [],
                    'total_tokens' => 250,
                ], 200)
                ->push([
                    'thread_id' => 'study-plan-test-thread',
                    'action' => 'reply',
                    'intent' => 'generate_document',
                    'stage' => 'plan_generated',
                    'plan_updated' => false,
                    'document_updated' => true,
                    'generated_document' => [
                        'document_kind' => 'study_plan_doc',
                        'title' => 'Plan ERCA: La Célula',
                        'subtitle' => 'Unidad 1 · Biología',
                        'subject_area' => 'Biología',
                        'estimated_duration' => '90 minutos',
                        'general_instructions' => 'Comprender la función celular con ejemplos cotidianos.',
                        'table_rows' => [[
                            'phase_or_label' => 'Experiencia (15 min)',
                            'objective' => 'Activar saberes previos sobre los seres vivos.',
                            'content_and_explanation' => 'Explicar con ejemplos sencillos cómo las células trabajan como una fábrica.',
                            'resources_and_assessment' => 'Pizarra y diálogo guiado.',
                        ]],
                        'sections' => [[
                            'heading' => 'Parte I · Preguntas',
                            'instructions' => 'Responde brevemente.',
                            'body' => 'Conceptos fundamentales de la célula.',
                            'items' => ['1. ¿Qué orgánulo produce ATP?'],
                            'image_ids' => [],
                            'answer_key' => ['1. La mitocondria.'],
                        ]],
                        'teacher_notes' => 'Valor: 10 puntos.',
                    ],
                    'assistant_message' => 'DOCUMENTO WORD GENERADO (Plan de estudio ERCA): Plan ERCA: La Célula',
                    'consumption_logs' => [],
                    'total_tokens' => 190,
                ], 200),
        ]);

        $this->actingAs($rep);
        $this->get('/representante/planes-estudio')->assertOk()->assertSee('Historial de planes de estudio');

        $component = Livewire::test(StudyPlans::class)
            ->callAction('create_plan', [
                'material_id' => $materialId,
                'title' => 'Plan Biología Unidad 1',
            ])
            ->assertSee('Diseño metodológico ERCA')
            ->assertDontSee('Aprobar y generar Plan en Word');

        $plan = StudyPlan::firstOrFail();
        $this->assertSame('erca', $plan->methodology);
        $this->assertEquals('awaiting_scope', $plan->stage);
        $this->assertEquals(1, $plan->messages()->count());

        $component
            ->set('chatInput', 'Trabaja de la página 1 a la 5')
            ->call('sendChatMessage')
            ->assertDontSee('Aprobar resumen y generar plan ERCA');

        $plan->refresh();
        $this->assertEquals('awaiting_summary_approval', $plan->stage);
        $this->assertEquals(1, $plan->page_start);

        $component
            ->set('chatInput', 'Sí, me parece bien, genera el plan ERCA')
            ->call('sendChatMessage')
            ->assertSee('Plan ERCA · La Célula')
            ->assertDontSee('Aprobar y generar Plan en Word')
            ->assertDontSee('Cambiar de unidad');

        $plan->refresh();
        $this->assertEquals('plan_generated', $plan->stage);
        $this->assertEquals(1, $plan->version);
        $this->assertCount(4, $plan->plan_json['phases']);

        $component
            ->set('chatInput', 'Sí, confirmo el plan')
            ->call('sendChatMessage')
            ->assertSee('Descargar Word (.docx)')
            ->assertDontSee('Aprobar y generar Plan en Word');

        $docMessage = $plan->messages()->reorder('id', 'desc')->firstOrFail();
        $this->assertTrue((bool) ($docMessage->meta['document_updated'] ?? false));
        $this->assertSame('Plan ERCA: La Célula', $docMessage->meta['document']['title'] ?? null);

        $docxResp = $this->get(route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $docMessage->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $docxBytes = $docxResp->getContent();
        $this->assertStringStartsWith('PK', $docxBytes);

        // Verify the generated Word file contains valid vertical flowing OOXML paragraphs (not table layout)
        $tmpDocx = tempnam(sys_get_temp_dir(), 'verify_docx_');
        file_put_contents($tmpDocx, $docxBytes);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($tmpDocx) === true);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($tmpDocx);

        $dom = new \DOMDocument;
        $this->assertTrue($dom->loadXML($xml));
        $this->assertStringNotContainsString('<w:tbl>', $xml);
        $this->assertStringContainsString('Desarrollo Metodológico ERCA', $xml);
        $this->assertStringContainsString('Experiencia (15 min)', $xml);

        // Another institution's user must not download this study plan's document
        $otherInst = Institution::create(['name' => 'Otro Colegio']);
        $outsider = new User;
        $outsider->forceFill([
            'name' => 'Externo',
            'email' => 'externo-doc@example.com',
            'password' => 'EducaIA2026!',
            'role' => 'representative',
            'institution_id' => $otherInst->id,
            'pending_activation' => false,
        ])->save();
        $outsider->assignRole('representative');
        ModulePermissions::syncForAcademic($outsider, ModulePermissions::all());

        $this->actingAs($outsider)
            ->get(route('library.study-plan.document.pdf', ['plan' => $plan->id, 'message' => $docMessage->id]))
            ->assertNotFound();
    }
}
