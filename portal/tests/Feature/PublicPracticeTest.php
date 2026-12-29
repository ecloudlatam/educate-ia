<?php

namespace Tests\Feature;

use App\Filament\Academic\Documents;
use App\Filament\Academic\Evaluations;
use App\Filament\Academic\Groups;
use App\Filament\Academic\Links;
use App\Filament\Academic\Results;
use App\Filament\Academic\Rubrics;
use App\Filament\Academic\Scenarios;
use App\Filament\Pages\Workspace;
use App\Models\User;
use App\Services\Practices;
use App\Services\Questionnaire;
use App\Services\QuestionnaireFormatter;
use App\Services\TeachingExamples;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PublicPracticeTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\WithIngestion;

    private function member(int $tenant, string $role = 'teacher'): User
    {
        $user = User::factory()->create(['institution_id' => $tenant, 'role' => $role]);
        $user->assignRole($role);

        return $user;
    }

    private function institution(): int
    {
        return DB::table('institutions')->insertGetId(['name' => fake()->unique()->company()]);
    }

    private function exam(User $user): int
    {
        return DB::table('exams')->insertGetId(['institution_id' => $user->institution_id, 'user_id' => $user->id, 'title' => 'Biología', 'questions' => '["¿Qué es ADN?"]', 'syllabus' => 'Genes', 'rubric' => 'Precisión']);
    }

    public function test_public_rehearsal_has_no_exam_content_or_attempt_and_requires_active_link(): void
    {
        $teacher = $this->member($this->institution());
        $url = (new Practices($teacher))->publish($this->exam($teacher), 1);
        config(['exam.internal_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['*/session' => Http::response(['signed_url' => 'wss://demo'])]);
        $this->withoutVite()->get($url)->assertOk()->assertSee('Probar llamada')->assertSee('Evaluación oficial');
        $this->get($url.'/ensayo')->assertOk()->assertSee('Sin calificación')->assertSee('01:00')
            ->assertSee('voice-stage')->assertDontSee('Precisión')->assertDontSee('ADN')->assertDontSee('Genes')
            ->assertSee('data-demo="1"', false);
        $this->postJson($url.'/ensayo/voz')->assertOk()->assertJsonPath('signed_url', 'wss://demo');
        foreach (['attempts', 'students', 'answers'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->travel(61)->minutes();
        $this->get($url.'/ensayo')->assertGone();
        $this->postJson($url.'/ensayo/voz')->assertGone();
        Http::assertSentCount(1);
    }

    public function test_duplicate_infractions_do_not_extend_the_six_second_window(): void
    {
        $this->freezeTime();
        $teacher = $this->member($this->institution());
        $url = (new Practices($teacher))->publish($this->exam($teacher), 1);
        config(['exam.ecuador_key' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['api.ecuadorapi.com/*' => Http::response(['data' => ['id' => '0100000000', 'full_name' => 'Participante demo']])]);
        $attempt = $this->post($url, ['cedula' => '0100000000', 'consent' => '1'])->assertRedirect()->headers->get('Location');

        $this->postJson($attempt.'/infraction', ['kind' => 'tab_switch'])
            ->assertOk()->assertJsonPath('recorded', true)->assertJsonPath('strikes', 1);
        $this->travel(6)->seconds();
        $this->postJson($attempt.'/infraction', ['kind' => 'window_blur'])
            ->assertOk()->assertJsonPath('recorded', false)->assertJsonPath('warning', 'tab_switch')->assertJsonPath('strikes', 1);
        $this->travel(1)->seconds();
        $this->postJson($attempt.'/infraction', ['kind' => 'window_blur'])
            ->assertOk()->assertJsonPath('recorded', true)->assertJsonPath('strikes', 2);
    }

    public function test_reusable_link_binds_independent_attempts_and_expires(): void
    {
        $this->freezeTime();
        $teacher = $this->member($this->institution());
        $url = (new Practices($teacher))->publish($this->exam($teacher), 24);
        $this->get($url)->assertOk()->assertSee('Cédula ecuatoriana');
        config(['exam.ecuador_key' => 'test', 'exam.internal_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['api.ecuadorapi.com/*' => Http::response(['data' => ['id' => '0100000000', 'full_name' => 'Participante demo']]), '*/session' => Http::response(['signed_url' => 'voice'])]);
        $input = ['cedula' => '0100000000', 'consent' => '1'];
        $this->post($url, ['cedula' => '0', 'consent' => '1'])->assertSessionHasErrors('cedula');
        $this->post($url, ['cedula' => '1100000000', 'consent' => '1'])->assertSessionHasErrors('cedula');
        $first = $this->post($url, $input)->assertRedirect()->headers->get('Location');
        $this->withoutVite()->get($first)->assertOk()->assertSee('Abrir cámara');
        $this->getJson("$first/state")->assertJsonPath('position', 0);
        $this->postJson("$first/voice")->assertOk();
        $this->postJson("$first/start", ['position' => 0, 'conversationId' => 'one'])->assertOk();
        $this->assertSame(60, DB::table('answers')->sole()->deadline - now()->timestamp);
        $this->flushSession();
        $this->get("$first/state")->assertForbidden();
        $second = $this->post($url, $input)->assertRedirect()->headers->get('Location');
        $this->assertNotEquals($first, $second);
        $this->assertDatabaseCount('students', 0);
        $this->assertDatabaseCount('attempts', 2);
        $this->assertDatabaseHas('attempts', ['participant' => 'Participante demo', 'student_id' => null, 'verified_at' => null]);
        $this->getJson("$second/state")->assertJsonPath('deadline', null);
        $this->travel(24)->hours();
        $this->get($url)->assertGone();
        $this->post($url, $input)->assertGone();
        Http::assertSentCount(4);
    }

    public function test_panels_and_library_scope(): void
    {
        $tenant = $this->institution();
        $teacher = $this->member($tenant);
        $rep = $this->member($tenant, 'representative');
        $other = $this->member($this->institution(), 'representative');
        $peer = $this->member($tenant);
        $id = $this->exam($teacher);
        $this->actingAs($teacher)->get('/docente')->assertOk()->assertDontSee('Registrar estudiante')->assertSee('Biología');
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        $virtualId = DB::table('materials')->insertGetId(['institution_id' => $tenant, 'user_id' => $teacher->id, 'kind' => 'questions', 'expected' => 'Ácido desoxirribonucleico', 'title' => 'Cuestionario ADN', 'usage_mode' => 'virtual_exam', 'body' => '¿Qué es ADN?']);
        Livewire::test(\App\Filament\Academic\QuestionGenerator::class)->assertActionDoesNotExist('create')->assertSee('Cuestionario ADN');
        Livewire::test(Workspace::class)->callAction('publish', ['hours' => 24], ['id' => $id])->assertRedirect();
        $this->actingAs($peer)->get('/docente/links')->assertOk()->assertDontSee('Biología');
        $this->get('/docente/generador-preguntas')->assertOk()->assertDontSee('Cuestionario ADN');
        $this->actingAs($other)->get('/representante/evaluaciones')->assertOk()->assertDontSee('Biología');
        $this->get('/representante/links')->assertOk()->assertDontSee('Biología');
        $this->actingAs($rep)->get('/representante')->assertOk()->assertSee('Invitar académico')->assertDontSee('Contraseña inicial');
        $this->get('/representante/links')->assertOk()->assertSee('Biología')->assertSee('Copiar enlace');
        $this->get('/representante/evaluaciones')->assertOk()->assertSee('Biología');
        $this->get('/representante/generador-preguntas')->assertOk()->assertSee('Cuestionario ADN');
        Filament::setCurrentPanel(Filament::getPanel('representative'));
        Livewire::test(Rubrics::class)->callAction('create', ['title' => 'Material', 'body' => 'Contenido'])->assertHasNoActionErrors();
        Livewire::test(Evaluations::class)->callAction('createExam', ['title' => 'Examen 2', 'syllabus' => 'Temario', 'questions_template' => $virtualId, 'rubric' => 'Puntaje'])->assertHasNoActionErrors()->assertSee('Examen 2');
        $this->assertDatabaseHas('exams', ['user_id' => $rep->id, 'title' => 'Examen 2']);
        Livewire::test(Links::class)->callAction('revoke', [], ['id' => DB::table('practice_links')->sole()->id])->assertSee('Revocado');
    }

    public function test_camera_warnings_suspend_after_three_strikes_and_block_reentry(): void
    {
        $teacher = $this->member($this->institution());
        $url = (new Practices($teacher))->publish($this->exam($teacher), 24);
        config(['exam.ecuador_key' => 'test', 'exam.internal_token' => 'test']);
        Http::fake([
            'api.ecuadorapi.com/api/v1/cedulas/0100000000/nombres' => Http::response(['data' => ['id' => '0100000000', 'full_name' => 'Participante demo']]),
            'api.ecuadorapi.com/api/v1/cedulas/0200000000/nombres' => Http::response(['data' => ['id' => '0200000000', 'full_name' => 'Otro participante']]),
            '*/presence' => Http::sequence()
                ->push(['people' => 1, 'center' => [.5, .5], 'detections' => [['label' => 'Persona', 'confidence' => 0.94, 'box' => [0.25, 0.1, 0.75, 0.9]]]])
                ->push(['people' => 1, 'center' => [.8, .5], 'detections' => [['label' => 'Persona', 'confidence' => 0.91, 'box' => [0.55, 0.1, 0.95, 0.9]]]])
                ->push(['people' => 0, 'detections' => []])
                ->push(['people' => 0, 'detections' => []])
                ->push([
                    'people' => 1,
                    'center' => [.5, .5],
                    'prohibited' => ['cell_phone'],
                    'detections' => [
                        ['kind' => 'person', 'label' => 'Persona', 'confidence' => 0.92, 'box' => [0.2, 0.1, 0.75, 0.9], 'prohibited' => false],
                        ['kind' => 'cell_phone', 'label' => 'Teléfono', 'confidence' => 0.88, 'box' => [0.55, 0.45, 0.78, 0.85], 'prohibited' => true],
                    ],
                ])
                ->push([
                    'people' => 1,
                    'center' => [.5, .5],
                    'prohibited' => ['cap'],
                    'detections' => [
                        ['kind' => 'person', 'label' => 'Persona', 'confidence' => 0.92, 'box' => [0.2, 0.1, 0.75, 0.9], 'prohibited' => false],
                        ['kind' => 'cap', 'label' => 'Gorra', 'confidence' => 0.82, 'box' => [0.3, 0.05, 0.65, 0.25], 'prohibited' => true],
                    ],
                ])
                ->push([
                    'people' => 1,
                    'center' => [.5, .5],
                    'prohibited' => ['cap'],
                    'detections' => [
                        ['kind' => 'person', 'label' => 'Persona', 'confidence' => 0.92, 'box' => [0.2, 0.1, 0.75, 0.9], 'prohibited' => false],
                        ['kind' => 'cap', 'label' => 'Gorra', 'confidence' => 0.85, 'box' => [0.3, 0.05, 0.65, 0.25], 'prohibited' => true],
                    ],
                ]),
        ]);
        $this->get($url)->assertOk()
            ->assertSee('Condiciones de la evaluación')
            ->assertSee('Acepto los términos, condiciones y reglas de supervisión')
            ->assertDontSee('EcuadorAPI');

        $base = $this->post($url, ['cedula' => '0100000000', 'consent' => '1'])->headers->get('Location');
        $attempt = DB::table('attempts')->sole();
        $this->assertSame('0100000000', $attempt->participant_id);

        $first = $this->postJson($base.'/presence', ['frame' => UploadedFile::fake()->create('frame.jpg', 12, 'image/jpeg')])
            ->assertOk()
            ->assertJsonPath('warning', null)
            ->assertJsonPath('people', 1)
            ->assertJsonPath('detections.0.label', 'Persona')
            ->assertJsonPath('strikes', 0)
            ->assertJsonPath('suspended', false);

        $this->postJson($base.'/presence', ['frame' => UploadedFile::fake()->create('frame.jpg', 12, 'image/jpeg')])
            ->assertOk()
            ->assertJsonPath('warning', 'movement')
            ->assertJsonPath('strikes', 1)
            ->assertJsonPath('suspended', false);

        $this->postJson($base.'/presence', ['frame' => UploadedFile::fake()->create('frame.jpg', 12, 'image/jpeg')])
            ->assertOk()
            ->assertJsonPath('warning', null)
            ->assertJsonPath('strikes', 1)
            ->assertJsonPath('suspended', false);

        $this->postJson($base.'/presence', ['frame' => UploadedFile::fake()->create('frame.jpg', 12, 'image/jpeg')])
            ->assertOk()
            ->assertJsonPath('warning', 'out_of_frame')
            ->assertJsonPath('strikes', 2)
            ->assertJsonPath('suspended', false);

        $this->postJson($base.'/camera-off')
            ->assertOk()
            ->assertJsonPath('warning', 'camera_off')
            ->assertJsonPath('strikes', 3)
            ->assertJsonPath('suspended', true);

        $this->assertDatabaseCount('camera_warnings', 3);
        $this->getJson($base.'/state')
            ->assertOk()
            ->assertJsonPath('finished', true)
            ->assertJsonPath('suspended', true)
            ->assertJsonPath('strikes', 3);

        // Simulate a cache miss so the suspension must be verified against SQL.
        $tracker = app(\App\Services\ProctoringTracker::class);
        $cache = app(\App\Proctoring\Application\Ports\IncidentCache::class);
        $cache->write($tracker->linkIdentityKey($attempt->practice_link_id, $attempt->participant_id), [], 300);
        $this->assertTrue($tracker->isSuspendedForLink($attempt->practice_link_id, $attempt->participant_id));

        // Same cédula cannot re-enter the suspended link, while another cédula can
        $this->post($url, ['cedula' => '0100000000', 'consent' => '1'])->assertSessionHasErrors('cedula');
        $otherBase = $this->post($url, ['cedula' => '0200000000', 'consent' => '1'])->assertRedirect()->headers->get('Location');

        $this->postJson($otherBase.'/presence', ['frame' => UploadedFile::fake()->create('frame.jpg', 12, 'image/jpeg')])
            ->assertOk()
            ->assertJsonPath('warning', 'cell_phone')
            ->assertJsonPath('prohibited.0', 'cell_phone')
            ->assertJsonPath('strikes', 1)
            ->assertJsonPath('suspended', false);

        // Accessory requires two consecutive frames to avoid flicker
        $this->postJson($otherBase.'/presence', ['frame' => UploadedFile::fake()->create('frame.jpg', 12, 'image/jpeg')])
            ->assertOk()
            ->assertJsonPath('warning', null)
            ->assertJsonPath('strikes', 1);
        $this->postJson($otherBase.'/presence', ['frame' => UploadedFile::fake()->create('frame.jpg', 12, 'image/jpeg')])
            ->assertOk()
            ->assertJsonPath('warning', 'cap')
            ->assertJsonPath('strikes', 2)
            ->assertJsonPath('suspended', false);

        // Tab switch triggers strike 3 and automatic suspension
        $this->postJson($otherBase.'/infraction', ['kind' => 'tab_switch'])
            ->assertOk()
            ->assertJsonPath('warning', 'tab_switch')
            ->assertJsonPath('strikes', 3)
            ->assertJsonPath('suspended', true);
    }

    public function test_one_call_confirmation_expiry_and_private_results(): void
    {
        $this->freezeTime();
        $teacher = $this->member($this->institution());
        $exam = $this->exam($teacher);
        DB::table('exams')->where('id', $exam)->update(['questions' => '["Uno","Dos"]', 'expected' => "Clave privada\nSolución final", 'document' => 'Texto de referencia']);
        $url = (new Practices($teacher))->publish($exam, 24);
        config(['exam.ecuador_key' => 'test', 'exam.internal_token' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['api.ecuadorapi.com/*' => Http::response(['data' => ['id' => '0100000000', 'full_name' => 'Demo']]),
            '*/session' => Http::response(['signed_url' => 'wss://test', 'knowledge_id' => 'doc', 'branch_id' => 'version']),
            '*/transcript/*' => Http::response(['branch' => 'version', 'score' => 83, 'reason' => 'Revisión por criterio', 'text' => 'texto',
                'entries' => [['at' => 6, 'text' => 'Primera'], ['at' => 25, 'text' => 'Segunda'], ['at' => 95, 'text' => 'Tardía']]])]);
        $base = $this->post($url, ['cedula' => '0100000000', 'consent' => '1'])->headers->get('Location');
        $this->postJson("$base/voice")->assertOk()->assertJsonMissingPath('branch_id')->assertDontSee('Clave privada');
        Http::assertSent(fn ($r) => $r->url() === config('exam.agents_url').'/session' && $r['exam']['expected'][0] === 'Clave privada' && $r['exam']['document'] === 'Texto de referencia');
        $turn = ['position' => 0, 'conversationId' => 'continuous'];
        $this->postJson("$base/start", $turn)->assertOk();
        $this->travel(14)->seconds();
        $this->postJson("$base/confirm", ['position' => 0, 'conversationId' => 'other'])->assertConflict();
        $this->postJson("$base/confirm", $turn)->assertJsonPath('position', 1);
        $this->travel(4)->seconds();
        $this->postJson("$base/start", ['position' => 1, 'conversationId' => 'continuous'])->assertJsonPath('deadline', now()->timestamp + 60);
        $this->postJson("$base/confirm", $turn)->assertJsonPath('position', 1);
        $this->travel(60)->seconds();
        $this->getJson("$base/state")->assertJsonPath('finished', true);
        $this->assertDatabaseCount('oral_calls', 1);
        $this->artisan('educa:results')->assertSuccessful();
        $this->assertDatabaseHas('answers', ['position' => 0, 'closed_by' => 'confirmed', 'transcript' => 'Primera']);
        $this->assertDatabaseHas('answers', ['position' => 1, 'closed_by' => 'timeout', 'transcript' => 'Segunda']);
        $this->assertDatabaseHas('attempts', ['suggested_grade' => 83, 'grade' => null]);
        $attemptId = DB::table('attempts')->sole()->id;
        $this->actingAs($teacher)->get(route('attempts.review', $attemptId))->assertOk()->assertSee('Clave privada')->assertSee('83/100')->assertSee('Descargar informe PDF');
        $pdf = $this->actingAs($teacher)->get(route('attempts.pdf', $attemptId))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $otherTeacher = $this->member($this->institution());
        $this->actingAs($otherTeacher)->get(route('attempts.pdf', $attemptId))->assertNotFound();
        $month = now()->timezone('America/Guayaquil')->format('Y-m');
        $report = $this->actingAs($teacher)->get(route('attempts.report.pdf', [
            'cedula' => '0100000000',
            'month' => $month,
            'exam_id' => $exam,
            'status' => 'finished',
        ]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $report->getContent());
        $this->assertStringContainsString($month, (string) $report->headers->get('Content-Disposition'));
        $this->assertStringContainsString('0100000000', (string) $report->headers->get('Content-Disposition'));

        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        $this->actingAs($teacher)->get('/docente/resultados')->assertOk()->assertSee('83/100 (IA)')->assertSee('2 respuestas');
        $this->get(route('attempts.review', $attemptId))->assertOk()->assertSee('Revisión por criterio')
            ->assertSee('Primera')->assertSee('Segunda')->assertSee('/docente/resultados')->assertSee('1 llamada');
        $this->actingAs($otherTeacher)->get('/docente/resultados')->assertOk()->assertDontSee('0100000000');
        \App\Services\ModulePermissions::syncForAcademic($otherTeacher, [\App\Services\ModulePermissions::LIBRARY]);
        $this->actingAs($otherTeacher->fresh())->get('/docente/resultados')->assertForbidden();
        $representative = $this->member($teacher->institution_id, 'representative');
        $this->actingAs($representative)->get('/representante/resultados')->assertOk()->assertSee('0100000000');
        $this->get(route('attempts.review', $attemptId))->assertOk()->assertSee('/representante/resultados');
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        Livewire::actingAs($teacher)
            ->test(Results::class)
            ->assertSee('Llamadas y resultados')
            ->assertSee('0100000000')
            ->filterTable('cedula', '0100000000')
            ->filterTable('month', $month)
            ->filterTable('exam_id', (string) $exam)
            ->filterTable('status', 'finished')
            ->assertSee('Demo')
            ->assertSee('Descargar reporte PDF');
        Http::assertSentCount(3);
    }

    public function test_document_processing(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mineru_doc_');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('full.md', "1. ¿Qué es ADN?\nRespuesta: texto\n| Pregunta | Respuesta |\n|---|---|\n| ¿Qué es ARN? | texto |");
        $zip->close();
        $zipBytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        $this->fakeMineruZip($zipBytes);
        $parsed = app(Questionnaire::class)->result('job');
        $this->assertSame(["document" => "1. ¿Qué es ADN?\nRespuesta: texto\n| Pregunta | Respuesta |\n|---|---|\n| ¿Qué es ARN? | texto |"], $parsed);
    }

    public function test_group_global_visibility_isolation_and_academic_templates(): void
    {
        $tenant = $this->institution();
        $rep = $this->member($tenant, 'representative');
        $teacherA = $this->member($tenant);
        $teacherB = $this->member($tenant);
        $teacherC = $this->member($tenant);

        // Representative creates two groups and assigns professionals
        $this->actingAs($rep);
        Filament::setCurrentPanel(Filament::getPanel('representative'));
        Livewire::test(Groups::class)
            ->callAction('createGroup', [
                'name' => 'Contabilidad',
                'description' => 'Evaluaciones contables',
                'members' => [$teacherA->id, $teacherB->id],
            ])
            ->assertHasNoActionErrors()
            ->assertSee('Contabilidad');

        Livewire::test(Groups::class)
            ->callAction('createGroup', [
                'name' => 'Química',
                'members' => [$teacherC->id],
            ])
            ->assertHasNoActionErrors();

        $accountingGroupId = DB::table('groups')->where('name', 'Contabilidad')->value('id');
        $this->assertSame([$accountingGroupId], $teacherA->groupIds());
        $this->assertSame([$accountingGroupId], $teacherB->groupIds());

        // Representative can also invite a new professional directly from Grupos
        Livewire::test(Groups::class)
            ->callAction('inviteProfessional', [
                'name' => 'Nuevo Evaluador',
                'email' => 'evaluador@example.test',
                'group_ids' => [$accountingGroupId],
            ])
            ->assertHasNoActionErrors();
        $invited = User::query()->where('email', 'evaluador@example.test')->sole();
        $this->assertSame([$accountingGroupId], $invited->groupIds());
        $this->get('/representante/groups')->assertOk()->assertSee('Organización')->assertSee('Biblioteca')->assertSee('Nuevo Evaluador');

        // Teacher A creates an exam in Contabilidad using the accounting template
        $tpl = TeachingExamples::fields('exam', 'accounting');
        $this->assertStringContainsString('Contabilidad', $tpl['title']);
        $this->assertStringContainsString('30 puntos', $tpl['rubric']);

        $this->actingAs($teacherA);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        $virtualId = DB::table('materials')->insertGetId([
            'institution_id' => $teacherA->institution_id, 'group_id' => $accountingGroupId, 'user_id' => $teacherA->id,
            'kind' => 'questions', 'usage_mode' => 'virtual_exam', 'title' => $tpl['title'],
            'body' => $tpl['questions'], 'expected' => $tpl['expected'], 'document' => $tpl['document'],
        ]);
        Livewire::test(Workspace::class)
            ->callAction('createExam', [
                'questions_template' => $virtualId,
                'title' => $tpl['title'],
                'syllabus' => $tpl['syllabus'],
                'questions' => $tpl['questions'],
                'expected' => $tpl['expected'],
                'document' => $tpl['document'],
                'rubric' => $tpl['rubric'],
            ])
            ->assertHasNoActionErrors();

        $exam = DB::table('exams')->sole();
        $this->assertSame($accountingGroupId, (int) $exam->group_id);
        $examId = $exam->id;
        $linkUrl = (new Practices($teacherA))->publish($examId, 24);
        $attemptId = DB::table('attempts')->insertGetId([
            'exam_id' => $examId,
            'participant' => 'Estudiante Contabilidad',
            'participant_id' => '0911111111',
            'token_hash' => hash('sha256', 'group-attempt-token'),
            'created_at' => now()->timestamp,
            'expires_at' => now()->addHours(2)->timestamp,
            'finished_at' => now()->timestamp,
        ]);

        // Teacher B (same group) sees the evaluation, link, review, individual PDF, and group PDF report
        $this->actingAs($teacherB)->get('/docente')->assertOk()->assertSee('Contabilidad · Partida doble');
        $this->get('/docente/links')->assertOk()->assertSee('Contabilidad · Partida doble');
        $this->get(route('attempts.review', $attemptId))->assertOk()->assertSee('Estudiante Contabilidad');
        $this->get(route('attempts.pdf', $attemptId))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('attempts.report.pdf', ['group_id' => $accountingGroupId]))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Teacher C (different group) is strictly isolated
        $this->actingAs($teacherC)->get('/docente')->assertOk()->assertDontSee('Contabilidad · Partida doble');
        $this->get('/docente/links')->assertOk()->assertDontSee('Contabilidad · Partida doble');
        $this->get(route('attempts.review', $attemptId))->assertNotFound();
        $this->get(route('attempts.pdf', $attemptId))->assertNotFound();
        $this->assertNotEmpty($linkUrl);

        // Representative creates a rubric -> auto-assigned to General group, visible to ALL academics
        $this->actingAs($rep);
        Filament::setCurrentPanel(Filament::getPanel('representative'));
        Livewire::test(Rubrics::class)
            ->callAction('create', [
                'title' => 'Rúbrica Institucional General',
                'body' => 'Rúbrica estándar para toda la institución.',
            ])
            ->assertHasNoActionErrors();

        $generalGroupId = \App\Models\Group::generalIdForInstitution($tenant);
        $this->assertNotNull($generalGroupId);
        $this->assertDatabaseHas('materials', ['title' => 'Rúbrica Institucional General', 'group_id' => $generalGroupId]);

        // Academic A creates a group-scoped rubric without selecting a group -> auto-assigned to Contabilidad
        $this->actingAs($teacherA);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        Livewire::test(Rubrics::class)
            ->callAction('create', [
                'title' => 'Rúbrica Privada Contabilidad',
                'body' => 'Solo para académicos de Contabilidad.',
            ])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('materials', ['title' => 'Rúbrica Privada Contabilidad', 'group_id' => $accountingGroupId]);

        // Academic C (Química) sees General items from Representative, but NEVER Contabilidad items
        $this->actingAs($teacherC)->get('/docente/rubrics')->assertOk()
            ->assertSee('Rúbrica Institucional General')
            ->assertDontSee('Rúbrica Privada Contabilidad');
        // Representative has global visibility across General + Contabilidad
        $this->actingAs($rep)->get('/representante/rubrics')->assertOk()
            ->assertSee('Rúbrica Institucional General')
            ->assertSee('Rúbrica Privada Contabilidad');

        // Module permissions (Spatie): revoking module.library from Teacher C blocks library pages AND PDF/DOCX routes (403)
        \App\Services\ModulePermissions::syncForAcademic($teacherC, [\App\Services\ModulePermissions::EVALUATIONS]);
        $this->actingAs($teacherC)->get('/docente/documents')->assertForbidden();
        $this->actingAs($teacherC)->get('/docente/generador-preguntas')->assertForbidden();
        $this->actingAs($teacherC)->get('/docente/rubrics')->assertForbidden();
        $this->actingAs($teacherC)->get('/docente/consumo-api')->assertForbidden();
        $this->actingAs($teacherC)->get('/docente/grupos-estudiantes')->assertForbidden();
        $this->actingAs($teacherC)->get('/docente')->assertOk();

        // Student groups roster creation & member verification
        $this->actingAs($teacherA);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        Livewire::test(\App\Filament\Academic\StudentGroups::class)
            ->callAction('createStudentGroup', [
                'name' => '10mo A · Contabilidad',
                'description' => 'Estudiantes habilitados',
                'initial_list' => "0911111111, Ana Pérez\n0922222222; Luis Vega",
            ])
            ->assertHasNoActionErrors()
            ->assertSee('10mo A · Contabilidad');

        $studentGroupId = (int) DB::table('student_groups')->where('name', '10mo A · Contabilidad')->value('id');
        $this->assertDatabaseHas('student_group_members', ['student_group_id' => $studentGroupId, 'identification' => '0911111111']);
        $this->assertDatabaseHas('student_group_members', ['student_group_id' => $studentGroupId, 'identification' => '0922222222']);

        // Printable questionnaire PDF (Student exam + Teacher key) with structured types
        $matId = DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'group_id' => $accountingGroupId,
            'user_id' => $teacherA->id,
            'kind' => 'questions',
            'usage_mode' => 'physical_exam',
            'title' => 'Lenguaje · Parcial 1',
            'body' => implode("\n", [
                'Relacione cada sección del libro con su definición: 1. Evaluación diagnóstica, 2. Apertura de unidad. Opciones: a) Presenta la ruta de aprendizaje, b) Batería de preguntas previas',
                '¿Qué incluye el Portafolio Mentor? A) Libros oficiales y planificaciones. B) Solo textos impresos. C) Solo chatbot. D) Ninguna.',
                'Indique si la siguiente afirmación es Verdadero o Falso: El bloque inicia con activación de saberes previos.',
                '¿Cuáles son las tres etapas del Bloque Lectura?',
            ]),
            'expected' => implode("\n", [
                '1-b, 2-a (Página 6)',
                'Respuesta correcta: A (Página 5)',
                'Verdadero (Página 6)',
                'Antes, durante y después de la lectura.',
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $items = app(QuestionnaireFormatter::class)->items(DB::table('materials')->find($matId));
        $this->assertCount(4, $items);
        $this->assertSame('matching', $items[0]['type']);
        $this->assertCount(2, $items[0]['matching_left']);
        $this->assertCount(2, $items[0]['matching_right']);
        $this->assertSame('multiple_choice', $items[1]['type']);
        $this->assertCount(4, $items[1]['options']);
        $this->assertSame('true_false', $items[2]['type']);
        $this->assertSame('open_ended', $items[3]['type']);

        // Teammate in same group can download both Student Exam PDF and Teacher Key PDF
        $examPdf = $this->actingAs($teacherB)->get(route('library.questionnaire.pdf', ['material' => $matId]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $examPdf->getContent());
        $this->assertStringContainsString('examen.pdf', (string) $examPdf->headers->get('Content-Disposition'));

        $keyPdf = $this->actingAs($teacherB)->get(route('library.questionnaire.pdf', ['material' => $matId, 'answers' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $keyPdf->getContent());
        $this->assertStringContainsString('clave-docente.pdf', (string) $keyPdf->headers->get('Content-Disposition'));

        // Teacher C has module.library revoked -> blocked with 403 on both PDF and DOCX
        $this->actingAs($teacherC)->get(route('library.questionnaire.pdf', ['material' => $matId]))->assertForbidden();
        $this->actingAs($teacherC)->get(route('library.questionnaire.docx', ['material' => $matId]))->assertForbidden();
    }

    public function test_id_restricted_practice_link_only_allows_students_in_assigned_student_group(): void
    {
        $tenant = $this->institution();
        $teacher = $this->member($tenant);
        $examId = $this->exam($teacher);

        $studentGroupId = (int) DB::table('student_groups')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $teacher->id,
            'name' => 'Cohorte Restringida',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('student_group_members')->insert([
            'student_group_id' => $studentGroupId,
            'identification' => '0911111111',
            'name' => 'Ana Pérez',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $restrictedUrl = (new Practices($teacher))->publish($examId, 24, $studentGroupId);
        $restrictedToken = basename((string) parse_url($restrictedUrl, PHP_URL_PATH));

        config(['exam.ecuador_key' => 'test']);
        Http::fake([
            'api.ecuadorapi.com/api/v1/cedulas/0911111111/nombres' => Http::response(['data' => ['id' => '0911111111', 'full_name' => 'Ana Pérez']]),
        ]);

        // Unauthorized cedula is rejected before starting exam
        $this->post("/practica/{$restrictedToken}", ['cedula' => '0999999999', 'consent' => '1'])
            ->assertSessionHasErrors('cedula');
        // Authorized cedula in student_group_members is allowed
        $this->post("/practica/{$restrictedToken}", ['cedula' => '0911111111', 'consent' => '1'])
            ->assertRedirect();
    }
}
