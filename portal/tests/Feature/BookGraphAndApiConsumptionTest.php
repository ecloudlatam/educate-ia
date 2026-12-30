<?php

namespace Tests\Feature;

use App\Filament\Academic\ApiConsumptions;
use App\Filament\Academic\Documents;
use App\Filament\Academic\QuestionGenerator;
use App\Filament\Pages\Workspace;
use App\Models\User;
use App\Services\BookIndexer;
use App\Services\Questionnaire;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tests\WithIngestion;

class BookGraphAndApiConsumptionTest extends TestCase
{
    use RefreshDatabase;
    use WithIngestion;

    private function member(int $tenant, string $role = 'teacher'): User
    {
        $user = User::factory()->create(['institution_id' => $tenant, 'role' => $role]);
        $user->assignRole($role);

        return $user;
    }

    private function institution(): int
    {
        return (int) DB::table('institutions')->insertGetId(['name' => fake()->unique()->company()]);
    }

    public function test_llamaparse_extracts_chapters_and_images_runs_question_graph_nodes_and_logs_api_consumption(): void
    {
        $this->fakePageDecisions([
            ['chapter', 'Capítulo 1: La Célula'], ['section', '1.1 Membrana Plasmática'], ['chapter', 'Capítulo 2: Genética Molecular'],
        ]);
        Storage::fake('local');
        config([
            'exam.internal_token' => null,
            'exam.gemini_key' => 'gemini-test-key',
            'exam.gemini_model' => 'gemini-2.5-flash',
        ]);

        $tenant = $this->institution();
        $rep = $this->member($tenant, 'representative');
        $teacher = $this->member($tenant, 'teacher');
        $outsider = $this->member($this->institution(), 'teacher');

        $groupId = (int) DB::table('groups')->insertGetId([
            'institution_id' => $tenant,
            'name' => 'Biología Semestre 1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $teacher->syncInstitutionGroups([$groupId]);

        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'group_id' => $groupId,
            'user_id' => $teacher->id,
            'kind' => 'questions',
            'title' => 'Libro Biología Celular (300 págs)',
            'body' => '',
            'parse_job' => 'job-book-300',
            'parse_options' => json_encode(['provider' => 'mineru', 'tier' => 'standard', 'extract_images' => true]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $bookZipPath = tempnam(sys_get_temp_dir(), 'mineru_book300_');
        $bookZip = new \ZipArchive;
        $bookZip->open($bookZipPath, \ZipArchive::OVERWRITE);
        $bookZip->addFromString('book_content_list.json', json_encode([
            ['type' => 'text', 'text' => 'Capítulo 1: La Célula', 'text_level' => 1, 'page_idx' => 0],
            ['type' => 'text', 'text' => 'La célula es la unidad estructural de los seres vivos. La mitocondria produce ATP.', 'page_idx' => 0],
            ['type' => 'image', 'img_path' => 'images/page_1_mitocondria.png', 'image_caption' => ['Mitocondria'], 'page_idx' => 0],
            ['type' => 'text', 'text' => '1.1 Membrana Plasmática', 'text_level' => 2, 'page_idx' => 1],
            ['type' => 'table', 'table_body' => "| Componente | Función |\n|---|---|\n| Fosfolípidos | Bicapa selectiva |", 'page_idx' => 1],
            ['type' => 'text', 'text' => 'Capítulo 2: Genética Molecular', 'text_level' => 1, 'page_idx' => 3],
            ['type' => 'text', 'text' => 'El ADN almacena información hereditaria mediante nucleótidos exclusivos del capítulo dos.', 'page_idx' => 3],
            ['type' => 'image', 'img_path' => 'images/page_4_adn.png', 'image_caption' => ['ADN'], 'page_idx' => 3],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $bookZip->addFromString('images/page_1_mitocondria.png', $fakePng);
        $bookZip->addFromString('images/page_4_adn.png', $fakePng);
        $bookZip->close();
        $bookZipBytes = (string) file_get_contents($bookZipPath);
        @unlink($bookZipPath);

        $this->fakeMineruZip($bookZipBytes);

        Http::preventStrayRequests();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'subject_area' => 'Biología Celular · Bioenergética y Membrana',
                                'content_summary' => 'Aborda la función energética de la mitocondria y la permeabilidad selectiva de la bicapa fosfolipídica.',
                                'excluded_editorial_notes' => ['Portada y preliminares'],
                                'learning_objectives' => ['Explicar la síntesis de ATP', 'Analizar la función de los fosfolípidos'],
                                'assignments' => [
                                    [
                                        'question_type' => 'multiple_choice',
                                        'focus_topics' => ['Producción de ATP en mitocondria'],
                                        'cognitive_level' => 'Comprensión',
                                        'target_pages' => [1],
                                        'guidance' => 'Contextualizar el proceso energético celular.',
                                    ],
                                    [
                                        'question_type' => 'true_false',
                                        'focus_topics' => ['Bicapa fosfolipídica selectiva'],
                                        'cognitive_level' => 'Análisis',
                                        'target_pages' => [2],
                                        'guidance' => 'Evaluar la función de la membrana plasmática.',
                                    ],
                                    [
                                        'question_type' => 'image_choice',
                                        'focus_topics' => ['Identificación de la mitocondria'],
                                        'cognitive_level' => 'Reconocimiento visual',
                                        'target_pages' => [1],
                                        'guidance' => 'Usar el diagrama celular real.',
                                    ],
                                ],
                            ], JSON_UNESCAPED_UNICODE),
                        ]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 310, 'candidatesTokenCount' => 120, 'totalTokenCount' => 430],
                ])
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'items' => [[
                                    'topic' => 'Producción de ATP',
                                    'page_ref' => 1,
                                    'compiled_question' => '¿Qué orgánulo produce ATP? Opciones: A) Mitocondria | B) Ribosoma | C) Lisosoma | D) Aparato de Golgi',
                                    'compiled_answer' => 'A) Mitocondria — produce ATP en la respiración celular (pág. 1).',
                                    'options' => ['A) Mitocondria', 'B) Ribosoma', 'C) Lisosoma', 'D) Aparato de Golgi'],
                                ]],
                            ], JSON_UNESCAPED_UNICODE),
                        ]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 420, 'candidatesTokenCount' => 95, 'totalTokenCount' => 515],
                ])
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'items' => [[
                                    'topic' => 'Bicapa lipídica',
                                    'page_ref' => 2,
                                    'compiled_question' => 'Verdadero o falso: Los fosfolípidos forman una bicapa selectiva en la membrana plasmática.',
                                    'compiled_answer' => 'Verdadero — tabla de componentes de la página 2.',
                                ]],
                            ], JSON_UNESCAPED_UNICODE),
                        ]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 410, 'candidatesTokenCount' => 70, 'totalTokenCount' => 480],
                ])
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'items' => [[
                                    'prompt_stem' => 'Seleccione la imagen correcta con una X que muestra la mitocondria celular:',
                                    'correct_slot' => 'IMG_1',
                                    'explanation' => 'La figura de la página 1 ilustra la estructura mitocondrial.',
                                    'slot_descriptions' => ['IMG_1: Diagrama de mitocondria'],
                                ]],
                            ], JSON_UNESCAPED_UNICODE),
                        ]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 680, 'candidatesTokenCount' => 110, 'totalTokenCount' => 790],
                ])
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'body' => 'Eres asistente de laboratorio y debes explicar la función energética de la célula y su membrana.',
                                'goal' => 'Diferenciar la producción de ATP y la permeabilidad selectiva.',
                            ], JSON_UNESCAPED_UNICODE),
                        ]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 350, 'candidatesTokenCount' => 85, 'totalTokenCount' => 435],
                ]),
        ]);

        // 1. Automatic scheduled command processes LlamaParse result, indexes chapters/chunks, and downloads images
        $this->artisan('educa:documents')->assertSuccessful();

        $updatedBook = DB::table('materials')->find($materialId);
        $this->assertNull($updatedBook->parse_job);
        $this->assertSame(4, (int) $updatedBook->page_count);
        $this->assertSame(2, (int) $updatedBook->images_count);

        $sections = DB::table('book_sections')->where('material_id', $materialId)->orderBy('position')->get();
        $this->assertGreaterThanOrEqual(2, $sections->count());
        $chapterOne = $sections->firstWhere('title', 'Capítulo 1: La Célula');
        $chapterTwo = $sections->firstWhere('title', 'Capítulo 2: Genética Molecular');
        $this->assertNotNull($chapterOne);
        $this->assertNotNull($chapterTwo);
        $this->assertSame(1, (int) $chapterOne->page_start);
        $this->assertSame(4, (int) $chapterTwo->page_start);

        // Verify extracted image route works for authorized group member and blocks outsiders
        $firstImage = DB::table('book_images')->where('material_id', $materialId)->orderBy('page_number')->first();
        $this->assertNotNull($firstImage);
        $this->actingAs($teacher)->get(route('library.image', $firstImage->id))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($outsider)->get(route('library.image', $firstImage->id))->assertNotFound();

        // 2. Academic executes the Question Generator (physical exam with exact per-type quantities, NO image_choice and NO scenarios!)
        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));

        Livewire::test(QuestionGenerator::class)
            ->callAction('generateGraph', [
                'usage_mode' => 'physical_exam',
                'source_material_id' => $materialId,
                'section_ids' => [$chapterOne->id],
                'title' => 'Parcial 1 · Capítulo 1 Célula',
                'qty_multiple_choice' => 1,
                'qty_true_false' => 1,
                'qty_open_ended' => 0,
                'qty_fill_blank' => 0,
                'qty_matching' => 0,
                'qty_sequence' => 0,
            ])
            ->assertHasNoActionErrors()
            ->assertSee('Parcial 1 · Capítulo 1 Célula');

        // Verify Chapter 2 text ("nucleótidos exclusivos del capítulo dos") was NOT sent to Gemini (0-token SQL chapter slicing!)
        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return false;
            }
            $body = $request->body();

            return str_contains($body, 'mitocondria') && ! str_contains($body, 'nucleótidos exclusivos del capítulo dos');
        });

        $generatedQuestionnaire = DB::table('materials')
            ->where('kind', 'questions')
            ->where('title', 'Parcial 1 · Capítulo 1 Célula')
            ->first();
        $this->assertNotNull($generatedQuestionnaire);
        $this->assertSame('physical_exam', $generatedQuestionnaire->usage_mode);
        $this->assertStringContainsString('Mitocondria', $generatedQuestionnaire->body);
        $this->assertStringContainsString('Verdadero o falso', $generatedQuestionnaire->body);

        // Verify both PDF and Word (.docx) printable downloads work for the physical exam
        $this->actingAs($teacher)->get(route('library.questionnaire.pdf', ['material' => $generatedQuestionnaire->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $docxResp = $this->actingAs($teacher)->get(route('library.questionnaire.docx', ['material' => $generatedQuestionnaire->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->assertStringStartsWith('PK', $docxResp->getContent());

        Livewire::test(Workspace::class)->call('mountAction', 'createExam', ['questionnaire' => $generatedQuestionnaire->id])->assertNotFound();
        Livewire::test(Workspace::class)->callAction('createExam', [
            'title' => 'Físico', 'syllabus' => 'Unidad 1', 'rubric' => '100 puntos',
            'questions_template' => $generatedQuestionnaire->id,
        ])->assertHasActionErrors(['questions_template']);
        $this->assertDatabaseCount('exams', 0);

        // 4. Verify API Consumption logs & new Filament section (1 MinerU + 1 Exam Planner + 2 Gemini nodes = 4 logs)
        $this->assertDatabaseCount('api_consumptions', 4);
        $this->assertDatabaseHas('api_consumptions', [
            'provider' => 'mineru',
            'group_id' => $groupId,
        ]);
        $this->assertDatabaseHas('api_consumptions', [
            'provider' => 'gemini',
            'extracted_type' => 'Nodo grafo: Arquitecto de Examen',
            'total_tokens' => 430,
        ]);
        $details = json_decode((string) $generatedQuestionnaire->details, true);
        $this->assertSame('Biología Celular · Bioenergética y Membrana', $details['exam_plan']['subject_area'] ?? null);
        $this->assertDatabaseHas('api_consumptions', [
            'provider' => 'gemini',
            'group_id' => $groupId,
            'user_id' => $teacher->id,
            'total_tokens' => 515,
        ]);

        Livewire::actingAs($teacher)
            ->test(ApiConsumptions::class)
            ->assertSee('Tokens totales')
            ->assertSee('Consumo individual por usuario y grupo')
            ->assertSee($teacher->name)
            ->assertSee('Biología Semestre 1')
            ->assertSee('Nodo grafo:');

        Filament::setCurrentPanel(Filament::getPanel('representative'));
        Livewire::actingAs($rep)
            ->test(ApiConsumptions::class)
            ->assertSee($teacher->name)
            ->assertSee('Créditos LlamaParse');

        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        Livewire::actingAs($outsider)
            ->test(ApiConsumptions::class)
            ->assertDontSee($teacher->name)
            ->assertDontSee('Biología Semestre 1');
    }

    public function test_portal_delegates_to_python_langgraph_service_and_records_langsmith_run_id(): void
    {
        config([
            'exam.agents_url' => 'http://agents.internal:8000',
            'exam.internal_token' => 'shared-internal-token',
            'exam.gemini_model' => 'gemini-2.5-flash',
        ]);

        $tenant = $this->institution();
        $teacher = $this->member($tenant, 'teacher');
        $groupId = (int) DB::table('groups')->insertGetId([
            'institution_id' => $tenant,
            'name' => 'Física I',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $teacher->syncInstitutionGroups([$groupId]);

        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'group_id' => $groupId,
            'user_id' => $teacher->id,
            'kind' => 'questions',
            'title' => 'Libro Termodinámica',
            'body' => '',
            'document' => "# Capítulo 1: Energía\nLa primera ley conserva la energía.\n\n# Capítulo 2: Entropía\nLa entropía aumenta.",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'agents.internal:8000/graph/questions' => Http::response([
                'langsmith_run_id' => 'ls-run-12345-uuid',
                'langsmith_project' => 'educate-ia',
                'langsmith_tracing' => true,
                'items' => [[
                    'type' => 'open_ended',
                    'type_label' => 'Preguntas abiertas',
                    'topic' => 'Primera ley',
                    'page_ref' => 1,
                    'compiled_question' => '¿Qué establece la primera ley?',
                    'compiled_answer' => 'La energía se conserva.',
                    'options' => [],
                    'image_options' => [],
                ]],
                'scenario' => [
                    'body' => 'Analizas un sistema térmico cerrado en laboratorio.',
                    'goal' => 'Aplicar la primera ley de la termodinámica.',
                ],
                'compiled_body' => '¿Qué establece la primera ley?',
                'compiled_expected' => 'La energía se conserva.',
                'traces' => [[
                    'node' => 'open_ended',
                    'status' => 'succeeded',
                    'count' => 1,
                    'tokens' => 610,
                    'langsmith_run_id' => 'ls-run-12345-uuid',
                ]],
                'consumption_logs' => [[
                    'provider' => 'gemini',
                    'model' => 'gemini-2.5-flash',
                    'extracted_type' => 'LangGraph · Preguntas abiertas',
                    'request_payload' => ['langsmith_run_id' => 'ls-run-12345-uuid', 'node' => 'node_open_ended'],
                    'response_payload' => ['langsmith_run_id' => 'ls-run-12345-uuid', 'tokens' => ['total' => 610]],
                    'prompt_tokens' => 490,
                    'completion_tokens' => 120,
                    'total_tokens' => 610,
                    'duration_ms' => 840,
                    'status' => 'succeeded',
                ]],
                'total_tokens' => 610,
            ]),
            'agents.internal:8000/graph/topology' => Http::response([
                'graph_id' => 'educa_question_graph',
                'nodes' => ['index_slice', 'node_open_ended', 'compile_material'],
                'mermaid' => 'graph TD; index_slice --> node_open_ended;',
                'langsmith_project' => 'educate-ia',
                'langsmith_tracing' => true,
            ]),
        ]);

        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));

        config(['queue.default' => 'database']);
        $form = [
            'usage_mode' => 'virtual_exam',
            'source_material_id' => $materialId,
            'title' => 'Parcial Termodinámica LangGraph',
            'oral_count' => 1,
        ];
        Livewire::test(QuestionGenerator::class)->callAction('generateGraph', $form)
            ->assertHasNoActionErrors()->assertSee('En cola');
        Livewire::test(QuestionGenerator::class)->callAction('generateGraph', $form)
            ->assertHasNoActionErrors();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseMissing('materials', ['title' => $form['title']]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/graph/questions'));

        auth()->logout();
        Queue::connection('database')->pop()->fire();
        $this->actingAs($teacher);
        Livewire::test(QuestionGenerator::class)->assertSee('Cuestionario generado');
        $this->assertDatabaseHas('question_generations', ['status' => 'completed', 'active_key' => null]);

        $created = DB::table('materials')->where('title', 'Parcial Termodinámica LangGraph')->sole();
        $this->assertStringContainsString('ls-run-12345-uuid', (string) $created->parse_options);

        foreach (['pdf', 'docx'] as $format) {
            $this->get(route('library.questionnaire.'.$format, $created->id))->assertNotFound();
        }
        Livewire::test(Workspace::class)->mountAction('createExam', ['questionnaire' => $created->id])
            ->assertSet('mountedActionsData.0.questions', '¿Qué establece la primera ley?')
            ->assertSet('mountedActionsData.0.expected', 'La energía se conserva.')
            ->set('mountedActionsData.0.syllabus', 'Termodinámica')
            ->set('mountedActionsData.0.rubric', 'Precisión conceptual 100 puntos.')
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseHas('exams', ['title' => $created->title, 'expected' => 'La energía se conserva.']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/graph/questions')
            && $request['questions_by_type'] === ['open_ended' => 1]);

        $log = DB::table('api_consumptions')->where('total_tokens', 610)->sole();
        $this->assertSame('LangGraph · Preguntas abiertas', $log->extracted_type);
        $this->assertStringContainsString('ls-run-12345-uuid', (string) $log->request_payload);

        Livewire::actingAs($teacher)
            ->test(ApiConsumptions::class)
            ->assertSee('LangGraph · Preguntas abiertas')
            ->mountAction('langgraphTopology')
            ->assertSee('educa_question_graph');
    }

    public function test_generation_rechecks_access_in_the_worker_and_releases_failed_requests(): void
    {
        config(['queue.default' => 'database']);
        Http::fake();
        $teacher = $this->member($this->institution());
        $sourceId = DB::table('materials')->insertGetId([
            'institution_id' => $teacher->institution_id, 'user_id' => $teacher->id, 'kind' => 'questions',
            'usage_mode' => 'source_document', 'title' => 'Libro', 'body' => 'Contenido',
        ]);
        $this->actingAs($teacher);
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        $form = ['usage_mode' => 'virtual_exam', 'oral_count' => 1, 'title' => 'Privado', 'source_material_id' => $sourceId];
        Livewire::test(QuestionGenerator::class)->callAction('generateGraph', $form)->assertHasNoActionErrors();
        $other = $this->member($teacher->institution_id);
        Livewire::actingAs($other)->test(QuestionGenerator::class)->assertDontSee('Privado');
        $teacher->forceFill(['pending_activation' => true])->save();
        $job = Queue::connection('database')->pop();
        try {
            $job->fire();
            $this->fail('El trabajo debió rechazar una cuenta inactiva.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
            $job->fail($error);
        }
        Http::assertNothingSent();
        $this->assertDatabaseHas('question_generations', ['status' => 'failed', 'active_key' => null]);
        $this->assertDatabaseMissing('materials', ['title' => 'Privado']);
        $teacher->forceFill(['pending_activation' => false])->save();
        Livewire::actingAs($teacher)->test(QuestionGenerator::class)->assertSee('No se pudo generar')
            ->callAction('generateGraph', $form)->assertSee('En cola');
    }

    public function test_document_index_shows_all_subtopics_without_converting_source_text_to_questions(): void
    {
        $teacher = $this->member($this->institution(), 'teacher');
        $id = DB::table('materials')->insertGetId([
            'institution_id' => $teacher->institution_id, 'user_id' => $teacher->id, 'kind' => 'questions',
            'usage_mode' => 'source_document', 'title' => 'Libro de lengua', 'body' => '¿Cómo llegó el español a América?',
            'page_count' => 42, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $parent = null;
        foreach (range(1, 42) as $page) {
            $section = DB::table('book_sections')->insertGetId([
                'material_id' => $id, 'parent_id' => $parent, 'position' => $page, 'level' => $parent ? 2 : 1,
                'title' => $parent ? "Subtema $page" : 'Lengua y Cultura',
                'page_start' => $page, 'page_end' => $parent ? $page : 42,
            ]);
            $parent ??= $section;
        }
        Filament::setCurrentPanel(Filament::getPanel('teacher'));
        Livewire::actingAs($teacher)->test(Documents::class)
            ->assertSee('Subir documento')->assertSee('Ver índice')
            ->assertDontSee('Listo para Generador')
            ->mountTableAction('view', $id)
            ->assertSee('Índice del documento')->assertSee('Lengua y Cultura')
            ->assertSee('Subtema 42')->assertSee('Pág. 42')->assertSee('41 subtemas')
            ->assertDontSee('Pregunta abierta')->assertDontSee('¿Cómo llegó el español a América?')
            ->assertDontSee('tokens');
    }

    public function test_reader_searches_semantic_pages_and_respects_scope(): void
    {
        $tenant = $this->institution();
        $teacher = $this->member($tenant, 'teacher');
        $outsider = $this->member($this->institution(), 'teacher');
        $id = DB::table('materials')->insertGetId([
            'institution_id' => $tenant, 'user_id' => $teacher->id, 'kind' => 'questions',
            'usage_mode' => 'source_document', 'title' => 'Libro de prueba', 'body' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->fakePageDecisions([['skip', ''], ['chapter', 'Lengua y Cultura'], ['continue', '']]);
        app(BookIndexer::class)->indexPages($id, [
            ['page' => 13, 'markdown' => 'Índice impreso Lengua y Cultura'],
            ['page' => 14, 'markdown' => "## Escritura creativa\n\n**12.** **Elabora** el castellano con *énfasis* <script>alert(1)</script><img src=x onerror=alert(1)>\n\n* **a)** **Agrupen** los folletos\n\n<table><tr><td onclick=\"alert(1)\">¿Qué personajes participan en castellano?</td><td></td></tr></table>", 'footer' => '12'],
            ['page' => 15, 'markdown' => "Compara dos dialectos. 2 * 3 = 6\n\n| Dialecto | Región |\n| --- | --- |\n| Costeño | Costa |", 'footer' => 'Editorial'],
        ]);
        $url = route('library.reader', $id);
        $this->actingAs($teacher)->get($url.'?q=castellano')->assertOk()
            ->assertSee('Pág. 14 del archivo')->assertSee('pie · 12')
            ->assertSee('<h2>Escritura creativa</h2>', false)
            ->assertSee('<strong>12.</strong> <strong>Elabora</strong> el <mark>castellano</mark> con <em>énfasis</em>', false)
            ->assertSee('<li><strong>a)</strong> <strong>Agrupen</strong> los folletos</li>', false)
            ->assertSee('<div class="table-wrap"><table><tbody><tr><td>¿Qué personajes participan en <mark>castellano</mark>?</td><td></td></tr></tbody></table></div>', false)
            ->assertDontSee('<script>', false)
            ->assertDontSee('onerror=', false)
            ->assertDontSee('onclick=', false)
            ->assertDontSee('**')
            ->assertDontSee('## Escritura')
            ->assertSee('Siguiente');
        $this->get($url.'?q=Lengua')->assertSee('1 página encontrada');
        $this->get($url.'?q=personajes')->assertOk()
            ->assertSee('1 página encontrada')
            ->assertDontSee('<table><tr><td>');
        $this->get($url.'?page=15')->assertOk()
            ->assertSee('dialectos')
            ->assertSee('2 * 3 = 6')
            ->assertSee('<th>Dialecto</th>', false)
            ->assertSee('<td>Costeño</td>', false)
            ->assertDontSee('Número impreso');
        $this->get($url.'?page=77')->assertNotFound();
        $this->actingAs($outsider)->get($url)->assertNotFound();
    }

    public function test_mineru_extracts_pages_tables_and_renders_real_images_in_reader(): void
    {
        Storage::fake('local');
        $this->fakePageDecisions([['chapter', 'Escritura creativa']]);

        $tenant = $this->institution();
        $teacher = $this->member($tenant, 'teacher');
        $fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $teacher->id,
            'kind' => 'questions',
            'usage_mode' => 'source_document',
            'title' => 'Libro Lengua MinerU',
            'body' => '',
            'parse_job' => 'batch-109',
            'parse_options' => json_encode(['provider' => 'mineru', 'tier' => 'standard', 'extract_images' => true]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tmpZip = tempnam(sys_get_temp_dir(), 'mineru_portal_');
        $zip = new \ZipArchive;
        $zip->open($tmpZip, \ZipArchive::OVERWRITE);
        $zip->addFromString('book_content_list.json', json_encode([
            ['type' => 'text', 'text' => 'Escritura creativa', 'text_level' => 2, 'page_idx' => 0],
            ['type' => 'image', 'img_path' => 'images/diagrama_leyenda.png', 'image_caption' => ['Esquema de la leyenda'], 'page_idx' => 0],
            ['type' => 'table', 'table_body' => '<table><tr><td>¿Qué personajes participan?<img src="images/tabla_icono.png"/></td><td></td></tr></table>', 'page_idx' => 0],
            ['type' => 'text', 'text' => '![Externo](https://evil.example.com/pixel.png) <img src="https://evil.example.com/x.png" onerror="alert(1)">', 'page_idx' => 0],
            ['type' => 'discarded', 'text' => '107', 'page_idx' => 0],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $zip->addFromString('images/diagrama_leyenda.png', $fakePng);
        $zip->addFromString('images/tabla_icono.png', $fakePng);
        $zip->addFromString('images/no_referenciada.png', $fakePng);
        $zip->close();
        $zipBytes = (string) file_get_contents($tmpZip);
        @unlink($tmpZip);

        $this->fakeMineruZip($zipBytes);
        Http::preventStrayRequests();

        $material = DB::table('materials')->find($materialId);
        $result = app(Questionnaire::class)->result('batch-109', $material);
        $this->assertNotNull($result);
        $this->assertSame(1, $result['page_count']);
        $this->assertSame(2, $result['images_count']);

        $image = DB::table('book_images')->where('material_id', $materialId)->where('filename', 'diagrama_leyenda.png')->first();
        $tableImage = DB::table('book_images')->where('material_id', $materialId)->where('filename', 'tabla_icono.png')->first();
        $this->assertNotNull($image);
        $this->assertNotNull($tableImage);
        $this->assertDatabaseMissing('book_images', ['material_id' => $materialId, 'filename' => 'no_referenciada.png']);

        $expectedImgUrl = route('library.image', ['image' => $image->id], false);
        $expectedTableImgUrl = route('library.image', ['image' => $tableImage->id], false);
        $this->actingAs($teacher)->get(route('library.reader', $materialId))->assertOk()
            ->assertSee('Número impreso detectado en el pie · 107')
            ->assertSee('<h2>Escritura creativa</h2>', false)
            ->assertSee('src="'.$expectedImgUrl.'"', false)
            ->assertSee('src="'.$expectedTableImgUrl.'"', false)
            ->assertSee('loading="lazy"', false)
            ->assertSee('<div class="table-wrap"><table><tbody><tr><td>¿Qué personajes participan?<img src="'.$expectedTableImgUrl.'" loading="lazy"></td><td></td></tr></tbody></table></div>', false)
            ->assertDontSee('evil.example.com')
            ->assertDontSee('onerror=');

        $this->actingAs($teacher)->get($expectedImgUrl)->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_book_indexer_excludes_editorial_front_matter_and_toc_pages_from_slice(): void
    {
        $tenant = $this->institution();
        $teacher = $this->member($tenant, 'teacher');
        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $teacher->id,
            'kind' => 'questions',
            'title' => 'Lengua y Literatura 10',
            'body' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->fakePageDecisions([
            ['skip', ''], ['skip', ''], ['skip', ''], ['chapter', 'Unidad 1: La comunicación oral y la argumentación'],
        ]);
        $indexer = app(BookIndexer::class);
        $indexer->indexPages($materialId, [
            ['page' => 2, 'markdown' => "# Créditos\nISBN 978-9942-00-000-0. Derechos reservados. Prohibida su reproducción."],
            ['page' => 5, 'markdown' => "# Conoce tu libro\nEl Portafolio Mentor desarrollado por Maya Ediciones incluye libros de texto oficiales con respuestas, soporte técnico permanente y chatbot."],
            ['page' => 6, 'markdown' => "# Tabla de contenidos\nUnidad 1 Comunicación oral ...... 10\nUnidad 2 Lectura crítica ...... 34\nUnidad 3 Escritura académica ...... 62\nUnidad 4 Literatura latinoamericana ...... 90\nUnidad 5 Ortografía avanzada ...... 118"],
            ['page' => 10, 'markdown' => "# Unidad 1: La comunicación oral y la argumentación\nLa argumentación oral consiste en defender una tesis mediante razones verificables, evidencias y respeto a la audiencia."],
        ]);

        $options = $indexer->sectionOptions($materialId);
        $joinedOptions = implode(' | ', $options);
        $this->assertStringContainsString('Unidad 1: La comunicación oral', $joinedOptions);
        $this->assertStringNotContainsString('Conoce tu libro', $joinedOptions);
        $this->assertStringNotContainsString('Tabla de contenidos', $joinedOptions);

        $slice = $indexer->slice($materialId);
        $this->assertSame(10, $slice['page_start']);
        $this->assertStringContainsString('argumentación oral', $slice['text']);
        $this->assertStringNotContainsString('Portafolio Mentor', $slice['text']);
        $this->assertStringNotContainsString('ISBN', $slice['text']);
    }

    public function test_book_indexer_cleans_textbook_badges_curricular_codes_markdown_and_sums_parent_tokens(): void
    {
        $tenant = $this->institution();
        $teacher = $this->member($tenant, 'teacher');
        $materialId = (int) DB::table('materials')->insertGetId([
            'institution_id' => $tenant,
            'user_id' => $teacher->id,
            'kind' => 'questions',
            'title' => 'Lengua y Literatura 6',
            'body' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->fakePageDecisions([
            ['skip', ''], ['skip', ''], ['skip', ''], ['skip', ''],
            ['chapter', 'Unidad 1 Palabras para guardar las tradiciones'],
            ['section', 'La tradición oral y la leyenda'], ['section', 'El diálogo y la escucha activa'],
            ['continue', ''], ['chapter', 'Unidad 2 Leer para comprender el mundo'],
        ]);
        $indexer = app(BookIndexer::class);
        $indexer->indexPages($materialId, [
            ['page' => 1, 'markdown' => "# LENGUA Y LITERATURA\n## LIBRO RESUELTO\n# 6"],
            ['page' => 5, 'markdown' => "## Maya Ediciones: sembrando educación en Ecuador\nPortafolio Mentor para docentes."],
            ['page' => 7, 'markdown' => "## Secciones flotantes\nDescripción de recuadros laterales del libro."],
            ['page' => 10, 'markdown' => "## LL.3.1.1.\nEvaluación diagnóstica inicial.\n## LL.3.2.4.\nOtra destreza preliminar."],
            ['page' => 12, 'markdown' => "# Unidad 1** **Palabras para guardar las tradiciones\nIntroducción a las tradiciones orales del Ecuador y su valor cultural en las comunidades andinas y costeras."],
            ['page' => 15, 'markdown' => "## La tradición oral y la leyenda\n".str_repeat('Las leyendas ecuatorianas transmiten identidad, historia y memoria colectiva de generación en generación. ', 6)."\n## Mi experiencia\nPregunta breve.\n## 🤣 **Competencia socioemocional\nReflexión corta.\n## ✝️ **Competencia matemática\nDato breve.\n## Caja repetida\nContenido 1."],
            ['page' => 20, 'markdown' => "## El diálogo y la escucha activa\n".str_repeat('Dialogar con respeto permite intercambiar argumentos claros y construir acuerdos entre participantes. ', 6)."\n## Aprendo\nNota breve.\n## Caja repetida\nContenido 2."],
            ['page' => 24, 'markdown' => "## Caja repetida\nContenido 3.\n## Soy capaz\nCorto."],
            ['page' => 30, 'markdown' => "# Unidad 2** **Leer para comprender el mundo\n".str_repeat('La lectura inferencial permite deducir ideas implícitas a partir de pistas textuales y contextuales. ', 6)],
        ]);

        $options = $indexer->sectionOptions($materialId);
        $joined = implode("\n", $options);

        $this->assertStringContainsString('Unidad 1 Palabras para guardar las tradiciones (págs. 12–29', $joined);
        $this->assertStringContainsString('La tradición oral y la leyenda', $joined);
        $this->assertStringContainsString('El diálogo y la escucha activa', $joined);
        $this->assertStringContainsString('Unidad 2 Leer para comprender el mundo', $joined);

        $this->assertStringNotContainsString('**', $joined);
        $this->assertStringNotContainsString('Secciones flotantes', $joined);
        $this->assertStringNotContainsString('Maya Ediciones', $joined);
        $this->assertStringNotContainsString('LIBRO RESUELTO', $joined);
        $this->assertStringNotContainsString('LL.3.1.1', $joined);
        $this->assertStringNotContainsString('Competencia socioemocional', $joined);
        $this->assertStringNotContainsString('Competencia matemática', $joined);
        $this->assertStringNotContainsString('Mi experiencia', $joined);
        $this->assertStringNotContainsString('Aprendo', $joined);
        $this->assertStringNotContainsString('Caja repetida', $joined);

        $unitOne = DB::table('book_sections')
            ->where('material_id', $materialId)
            ->where('title', 'Unidad 1 Palabras para guardar las tradiciones')
            ->first();
        $this->assertNotNull($unitOne);
        $this->assertGreaterThan(300, (int) $unitOne->token_estimate);

        // Zero-credit reindex rebuilds cleanly from stored book_chunks without external calls
        Http::preventStrayRequests();
        $reindexed = $indexer->reindexFromStoredChunks($materialId);
        $this->assertGreaterThanOrEqual(4, $reindexed['sections_count']);
        $this->assertSame(30, $reindexed['page_count']);
    }
}
