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
    }
}
