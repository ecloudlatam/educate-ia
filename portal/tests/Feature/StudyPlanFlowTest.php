<?php

namespace Tests\Feature;

use App\Filament\Academic\StudyPlans;
use App\Models\Institution;
use App\Models\StudyPlan;
use App\Models\User;
use App\Services\ModulePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class StudyPlanFlowTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\WithIngestion;

    public function test_representative_can_create_study_plan_chat_refute_and_generate_erca(): void
    {
        config()->set('exam.agents_url', 'http://agents.test');
        config()->set('exam.internal_token', 'secret-token');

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
                'methodology' => 'erca',
                'title' => 'Plan Biología Unidad 1',
            ]);

        $plan = StudyPlan::firstOrFail();
        $this->assertEquals('awaiting_scope', $plan->stage);
        $this->assertEquals(1, $plan->messages()->count());

        $component
            ->set('chatInput', 'Trabaja de la página 1 a la 5')
            ->call('sendChatMessage');

        $plan->refresh();
        $this->assertEquals('awaiting_summary_approval', $plan->stage);
        $this->assertEquals(1, $plan->page_start);

        $component
            ->set('chatInput', 'Sí, me parece bien, genera el plan ERCA')
            ->call('sendChatMessage');

        $plan->refresh();
        $this->assertEquals('plan_generated', $plan->stage);
        $this->assertEquals(1, $plan->version);
        $this->assertCount(4, $plan->plan_json['phases']);

        $component
            ->set('chatInput', 'Genera un examen PDF para los estudiantes')
            ->call('sendChatMessage');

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
