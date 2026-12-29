<?php

namespace App\Questions\Infrastructure;

use App\Generation\Application\Ports\JsonGenerator;
use App\Questions\Application\GeneratedQuestions;
use App\Questions\Application\GenerationRequest;
use App\Questions\Application\Ports\QuestionGenerator;
use App\Questions\Domain\QuestionPolicy;
use Illuminate\Support\Facades\Storage;

final readonly class GeminiQuestions implements QuestionGenerator
{
    public function __construct(private JsonGenerator $gemini) {}

    public function generate(GenerationRequest $request): GeneratedQuestions
    {
        $source = $request->source;
        $slice = $request->slice;
        $sectionTitles = $request->sectionTitles;
        $contextExcerpt = $request->contextExcerpt;
        $selectedTypes = $request->selectedTypes;
        $perType = $request->perType;
        $questionsByType = $request->questionsByType;
        $groupId = $request->groupId;
        $config = $request->config;
        $sourceId = (int) $source->id;
        $state = [
            'source_material_id' => $sourceId,
            'source_title' => (string) $source->title,
            'institution_id' => (int) $config['institution_id'],
            'group_id' => $groupId,
            'user_id' => (int) $config['user_id'],
            'page_start' => $slice['page_start'],
            'page_end' => $slice['page_end'],
            'sections' => $slice['sections'],
            'section_titles' => $sectionTitles,
            'context_excerpt' => $contextExcerpt,
            'images' => $slice['images'],
            'exam_plan' => null,
            'items' => [],
            'covered_topics' => [],
            'total_tokens' => 0,
            'traces' => [[
                'node' => 'index_slice',
                'label' => 'Nodo PageIndex (Recorte SQL limpio)',
                'status' => 'succeeded',
                'pages' => "{$slice['page_start']}–{$slice['page_end']}",
                'chunks' => count($slice['chunks']),
                'images_found' => count($slice['images']),
                'tokens' => 0,
            ]],
        ];

        $this->executeExamPlannerNode($state, $selectedTypes, $perType, $questionsByType);

        foreach ($selectedTypes as $type) {
            if (count($state['items']) >= 30) {
                break;
            }
            $requestedForType = max(1, (int) ($questionsByType[$type] ?? $perType));
            $countForNode = min($requestedForType, 30 - count($state['items']));
            if ($type === 'image_choice') {
                $this->executeImageChoiceNode($state, $countForNode);
            } else {
                $this->executeTextQuestionNode($state, $type, $countForNode);
            }
        }

        if ($state['items'] === []) {
            throw new \RuntimeException('Ningún nodo del grafo pudo generar preguntas válidas. Revisa Consumo API.');
        }

        $items = QuestionPolicy::unique($state['items']);
        QuestionPolicy::validate($request->usageMode, $items);
        $scenario = ! empty($config['create_scenario'])
            ? $this->executeScenarioNode($state, trim((string) $config['title']), $sectionTitles) : null;

        return new GeneratedQuestions($items, $state['traces'], $state['total_tokens'],
            is_array($state['exam_plan']) ? $state['exam_plan'] : null, $scenario);
    }

    /**
     * Nodo Arquitecto de Examen: comprende el núcleo temático real, descarta preliminares editoriales
     * y reparte subtemas exclusivos a cada nodo generador.
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>  $selectedTypes
     */
    private function executeExamPlannerNode(array &$state, array $selectedTypes, int $perType, array $questionsByType = []): void
    {
        $nodesDesc = implode("\n", array_map(
            fn (string $t): string => "- `{$t}` (".(QuestionPolicy::QUESTION_TYPES[$t] ?? $t).'): '.max(1, (int) ($questionsByType[$t] ?? $perType)).' pregunta(s)',
            $selectedTypes
        ));
        $sections = is_array($state['section_titles'] ?? null) ? $state['section_titles'] : [];
        $sectionsLine = $sections !== []
            ? implode(', ', array_slice($sections, 0, 12))
            : "Páginas {$state['page_start']}–{$state['page_end']}";
        $excerpt = mb_substr((string) $state['context_excerpt'], 0, 36000);

        $prompt = <<<PROMPT
Actúas como el Arquitecto de Evaluaciones Académicas antes de generar preguntas.
Documento fuente: "{$state['source_title']}" (páginas {$state['page_start']} a {$state['page_end']}).
Secciones detectadas: {$sectionsLine}.

Nodos que van a redactar preguntas:
{$nodesDesc}

Instrucciones obligatorias:
1. Identifica el área disciplinar real y redacta un `content_summary` claro explicando los conceptos sustantivos que enseña el texto.
2. Detecta y lista en `excluded_editorial_notes` todo contenido editorial o meta-libro que NO debe evaluarse (editorial, portafolios comerciales como Portafolio Mentor/Maya Ediciones, portada, créditos, ISBN, índice, guía "Conoce tu libro", nombres de secciones como "Apertura de unidad" o "Página de entrada de bloque").
3. Crea exactamente UNA asignación en `assignments` por cada `question_type` listado arriba, con `focus_topics` COMPLETAMENTE DISTINTOS entre nodos (cero duplicación).
4. En `guidance`, indica cómo contextualizar las preguntas para que se entiendan por sí solas (nunca "¿qué dice la página X?").

FRAGMENTOS RECUPERADOS:
{$excerpt}
PROMPT;

        $schema = [
            'type' => 'OBJECT',
            'required' => ['subject_area', 'content_summary', 'assignments'],
            'properties' => [
                'subject_area' => ['type' => 'STRING'],
                'content_summary' => ['type' => 'STRING'],
                'excluded_editorial_notes' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'learning_objectives' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'assignments' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'required' => ['question_type', 'focus_topics'],
                        'properties' => [
                            'question_type' => ['type' => 'STRING'],
                            'focus_topics' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'cognitive_level' => ['type' => 'STRING'],
                            'target_pages' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER']],
                            'guidance' => ['type' => 'STRING'],
                        ],
                    ],
                ],
            ],
        ];

        try {
            $res = $this->gemini->generateJson([
                'system' => 'Eres un Arquitecto de Evaluaciones Académicas riguroso. Diseña planes conceptuales sin contenido editorial ni repetición de temas. Responde solo en JSON válido en español.',
                'prompt' => $prompt,
                'schema' => $schema,
                'extracted_type' => 'Nodo grafo: Arquitecto de Examen',
                'institution_id' => $state['institution_id'],
                'group_id' => $state['group_id'],
                'user_id' => $state['user_id'],
                'material_id' => $state['source_material_id'],
            ]);
        } catch (\Throwable $error) {
            $state['traces'][] = [
                'node' => 'plan_exam',
                'label' => 'Arquitecto de Examen (Planificación)',
                'status' => 'failed',
                'tokens' => 0,
                'error' => $error->getMessage(),
            ];

            return;
        }

        $state['total_tokens'] += $res['total_tokens'];
        $state['exam_plan'] = is_array($res['data'] ?? null) ? $res['data'] : null;
        $state['traces'][] = [
            'node' => 'plan_exam',
            'label' => 'Arquitecto de Examen (Planificación)',
            'status' => 'succeeded',
            'subject_area' => (string) ($state['exam_plan']['subject_area'] ?? ''),
            'assignments' => count(is_array($state['exam_plan']['assignments'] ?? null) ? $state['exam_plan']['assignments'] : []),
            'tokens' => $res['total_tokens'],
            'log_id' => $res['log_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function formatPlanDirective(array $state, string $type): string
    {
        $plan = is_array($state['exam_plan'] ?? null) ? $state['exam_plan'] : null;
        if ($plan === null) {
            return '';
        }

        $parts = [];
        $subject = QuestionPolicy::singleLine((string) ($plan['subject_area'] ?? ''), 200);
        $summary = QuestionPolicy::singleLine((string) ($plan['content_summary'] ?? ''), 700);
        if ($subject !== '' || $summary !== '') {
            $parts[] = trim("CONTEXTO DEL EXAMEN (Arquitecto): {$subject}. {$summary}");
        }

        $objectives = array_values(array_filter(array_map('strval', is_array($plan['learning_objectives'] ?? null) ? $plan['learning_objectives'] : [])));
        if ($objectives !== []) {
            $parts[] = 'Objetivos de aprendizaje: '.implode('; ', array_slice($objectives, 0, 5));
        }

        $excluded = array_values(array_filter(array_map('strval', is_array($plan['excluded_editorial_notes'] ?? null) ? $plan['excluded_editorial_notes'] : [])));
        if ($excluded !== []) {
            $parts[] = 'Contenido editorial DESCARTADO (prohibido evaluar): '.implode('; ', array_slice($excluded, 0, 6));
        }

        $myAssignment = null;
        $otherTopics = [];
        foreach (is_array($plan['assignments'] ?? null) ? $plan['assignments'] : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (($entry['question_type'] ?? null) === $type) {
                $myAssignment = $entry;
            } else {
                foreach (is_array($entry['focus_topics'] ?? null) ? $entry['focus_topics'] : [] as $t) {
                    $topic = trim((string) $t);
                    if ($topic !== '' && ! in_array($topic, $otherTopics, true)) {
                        $otherTopics[] = $topic;
                    }
                }
            }
        }

        if ($myAssignment !== null) {
            $focus = array_values(array_filter(array_map('strval', is_array($myAssignment['focus_topics'] ?? null) ? $myAssignment['focus_topics'] : [])));
            $pages = array_values(array_filter(array_map('strval', is_array($myAssignment['target_pages'] ?? null) ? $myAssignment['target_pages'] : [])));
            $level = trim((string) ($myAssignment['cognitive_level'] ?? ''));
            $guidance = trim((string) ($myAssignment['guidance'] ?? ''));
            if ($focus !== []) {
                $parts[] = 'SUBTEMAS EXCLUSIVOS ASIGNADOS A ESTE NODO: '.implode(' | ', $focus);
            }
            if ($level !== '') {
                $parts[] = "Nivel cognitivo requerido: {$level}";
            }
            if ($pages !== []) {
                $parts[] = 'Páginas prioritarias de contenido real: '.implode(', ', $pages);
            }
            if ($guidance !== '') {
                $parts[] = "Guía de redacción contextualizada: {$guidance}";
            }
        }

        if ($otherTopics !== []) {
            $parts[] = 'TEMAS RESERVADOS PARA OTROS NODOS (NO repetir): '.implode(' | ', array_slice($otherTopics, 0, 18));
        }

        return implode("\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function executeTextQuestionNode(array &$state, string $type, int $count): void
    {
        $typeLabel = QuestionPolicy::QUESTION_TYPES[$type] ?? $type;
        $planBlock = $this->formatPlanDirective($state, $type);
        $planPrefix = $planBlock !== '' ? "{$planBlock}\n\n" : '';
        $avoidList = $state['covered_topics'] !== []
            ? "\nEvita repetir conceptos ya cubiertos por nodos previos:\n- ".implode("\n- ", array_slice($state['covered_topics'], -20))
            : '';
        $tfBalance = $count >= 2
            ? ' Como se solicitan 2 o más ítems, EQUILIBRA OBLIGATORIAMENTE las respuestas: incluye al menos una afirmación VERDADERA y al menos una FALSA (alterando un concepto sustancial real).'
            : '';

        $typeInstructions = match ($type) {
            'multiple_choice' => 'Genera preguntas de OPCIÓN MÚLTIPLE con 4 alternativas claras (A, B, C, D) y una sola respuesta correcta respaldada por el texto. Los 3 distractores deben ser técnicamente plausibles y del mismo dominio conceptual; evalúa comprensión o aplicación real.',
            'open_ended' => 'Genera preguntas ABIERTAS analíticas, explicativas o de aplicación práctica que puedan responderse en 60 segundos demostrando comprensión real (por qué, cómo o para qué), junto con su respuesta esperada.',
            'true_false' => 'Genera afirmaciones conceptuales de VERDADERO O FALSO donde el participante indique si es Verdadero o Falso y justifique brevemente con base en el texto.'.$tfBalance,
            'fill_blank' => 'Genera enunciados de COMPLETAR usando "_____" únicamente en un término o concepto técnico central de la asignatura, con suficiente contexto en la frase para deducirlo sin ambigüedad, e indica el término exacto en la respuesta.',
            'matching' => 'Genera ejercicios de UNIR CON LÍNEA / RELACIONAR COLUMNAS con 3 pares numerados (1, 2, 3) y letras desordenadas (a, b, c) que relacionen CONCEPTOS, PROCESOS, AUTORES O FENÓMENOS DE LA ASIGNATURA con su definición o ejemplo (NUNCA secciones del libro).',
            'sequence' => 'Genera ejercicios de SECUENCIA LÓGICA / ORDENAMIENTO presentando 3 o 4 pasos desordenados con letras [A], [B], [C]... de un proceso, método o procedimiento real de la asignatura (NUNCA el orden del índice del libro).',
            default => 'Genera preguntas académicas conceptuales precisas basadas únicamente en el texto.',
        };

        $prompt = <<<PROMPT
Actúas como el nodo especializado "{$typeLabel}" dentro de un grafo RAG académico.
Documento fuente: {$state['source_title']} (páginas {$state['page_start']} a {$state['page_end']}).

{$planPrefix}Instrucción del nodo:
{$typeInstructions}
Cantidad exacta solicitada: {$count}.
Reglas estrictas de calidad pedagógica:
1. Usa ÚNICAMENTE contenido académico real presente en el fragmento recuperado debajo.
2. PROHIBIDO contenido editorial o meta-libro: nunca preguntes sobre editoriales, marcas o portafolios comerciales (ej. Portafolio Mentor, Maya Ediciones), portada, créditos, índice ni nombres de secciones del libro ("Apertura de unidad", "Evaluación diagnóstica", "Página de entrada de bloque", "Conoce tu libro").
3. PREGUNTAS AUTOCONTENIDAS: cada enunciado debe explicar claramente el tema o situación evaluada para entenderse por sí solo; nunca preguntes "¿qué dice la página X?" sin contextualizar.
4. Cada campo `compiled_question` debe caber en UNA SOLA LÍNEA de máximo 440 caracteres.
5. Cada campo `compiled_answer` debe caber en UNA SOLA LÍNEA con la respuesta correcta, justificación breve y página (pág. N).
{$avoidList}

FRAGMENTOS RECUPERADOS POR PAGEINDEX:
{$state['context_excerpt']}
PROMPT;

        $schema = [
            'type' => 'OBJECT',
            'required' => ['items'],
            'properties' => [
                'items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'required' => ['topic', 'page_ref', 'compiled_question', 'compiled_answer'],
                        'properties' => [
                            'topic' => ['type' => 'STRING'],
                            'page_ref' => ['type' => 'INTEGER'],
                            'compiled_question' => ['type' => 'STRING'],
                            'compiled_answer' => ['type' => 'STRING'],
                            'options' => [
                                'type' => 'ARRAY',
                                'items' => ['type' => 'STRING'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        try {
            $res = $this->gemini->generateJson([
                'system' => 'Eres un diseñador curricular universitario riguroso. Responde exclusivamente en JSON válido en español.',
                'prompt' => $prompt,
                'schema' => $schema,
                'extracted_type' => 'Nodo grafo: '.$typeLabel,
                'institution_id' => $state['institution_id'],
                'group_id' => $state['group_id'],
                'user_id' => $state['user_id'],
                'material_id' => $state['source_material_id'],
            ]);
        } catch (\Throwable $error) {
            $state['traces'][] = [
                'node' => $type,
                'label' => $typeLabel,
                'status' => 'failed',
                'count' => 0,
                'tokens' => 0,
                'error' => $error->getMessage(),
            ];

            return;
        }

        $state['total_tokens'] += $res['total_tokens'];
        $rawItems = is_array($res['data']['items'] ?? null) ? $res['data']['items'] : [];
        $added = 0;

        foreach (array_slice($rawItems, 0, $count) as $entry) {
            $q = QuestionPolicy::singleLine((string) ($entry['compiled_question'] ?? ''), 480);
            $a = QuestionPolicy::singleLine((string) ($entry['compiled_answer'] ?? '-'), 850);
            if ($q === '') {
                continue;
            }
            $state['items'][] = [
                'type' => $type,
                'type_label' => $typeLabel,
                'topic' => (string) ($entry['topic'] ?? ''),
                'page_ref' => (int) ($entry['page_ref'] ?? $state['page_start']),
                'compiled_question' => $q,
                'compiled_answer' => $a !== '' ? $a : '-',
                'options' => is_array($entry['options'] ?? null) ? $entry['options'] : [],
                'image_options' => [],
            ];
            if (! empty($entry['topic'])) {
                $state['covered_topics'][] = (string) $entry['topic'];
            }
            $added++;
        }

        $state['traces'][] = [
            'node' => $type,
            'label' => $typeLabel,
            'status' => 'succeeded',
            'count' => $added,
            'tokens' => $res['total_tokens'],
            'log_id' => $res['log_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function executeImageChoiceNode(array &$state, int $count): void
    {
        $typeLabel = QuestionPolicy::QUESTION_TYPES['image_choice'];
        /** @var list<object> $availableImages */
        $availableImages = $state['images'];

        $loadedImages = [];
        foreach (array_slice($availableImages, 0, 4) as $idx => $img) {
            if (! Storage::disk('local')->exists($img->storage_path)) {
                continue;
            }
            $bytes = Storage::disk('local')->get($img->storage_path);
            if (! $bytes || strlen($bytes) > 4_000_000) {
                continue;
            }
            $slot = 'IMG_'.($idx + 1);
            $loadedImages[$slot] = [
                'id' => (int) $img->id,
                'page_number' => (int) $img->page_number,
                'filename' => (string) $img->filename,
                'mime_type' => (string) ($img->mime_type ?: 'image/png'),
                'data_base64' => base64_encode($bytes),
            ];
        }

        if ($loadedImages === []) {
            $state['traces'][] = [
                'node' => 'image_choice',
                'label' => $typeLabel,
                'status' => 'skipped_no_images',
                'count' => 0,
                'tokens' => 0,
                'note' => 'No hay figuras extraídas por LlamaParse en las páginas seleccionadas.',
            ];

            return;
        }

        $geminiImages = [];
        $catalogLines = [];
        foreach ($loadedImages as $slot => $meta) {
            $label = "{$slot} (extraída de la página {$meta['page_number']}, archivo {$meta['filename']})";
            $catalogLines[] = "- {$label}";
            $geminiImages[] = [
                'label' => $label,
                'mime_type' => $meta['mime_type'],
                'data_base64' => $meta['data_base64'],
            ];
        }

        $effectiveCount = min($count, count($loadedImages));
        $catalog = implode("\n", $catalogLines);
        $excerpt = mb_substr((string) $state['context_excerpt'], 0, 18000);
        $planBlock = $this->formatPlanDirective($state, 'image_choice');
        $planPrefix = $planBlock !== '' ? "{$planBlock}\n\n" : '';

        $prompt = <<<PROMPT
Actúas como el nodo visual "{$typeLabel}" del grafo RAG.
{$planPrefix}Tienes estas imágenes reales extraídas directamente del PDF original del libro:
{$catalog}

Redacta {$effectiveCount} pregunta(s) del tipo "Seleccione la imagen correcta con una X" basadas en los diagramas reales del libro.
Reglas estrictas:
1. DESCARTA portadas, logotipos de editorial, íconos decorativos o banners de sección; evalúa únicamente diagramas, esquemas, gráficos o ilustraciones con valor académico real.
2. Formula consignas autocontenidas ligadas al contenido conceptual de la asignatura.

CONTEXTO DEL CAPÍTULO:
{$excerpt}
PROMPT;

        $schema = [
            'type' => 'OBJECT',
            'required' => ['items'],
            'properties' => [
                'items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'required' => ['prompt_stem', 'correct_slot', 'explanation'],
                        'properties' => [
                            'prompt_stem' => ['type' => 'STRING'],
                            'correct_slot' => ['type' => 'STRING'],
                            'explanation' => ['type' => 'STRING'],
                            'slot_descriptions' => [
                                'type' => 'ARRAY',
                                'items' => ['type' => 'STRING'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        try {
            $res = $this->gemini->generateJson([
                'system' => 'Analizas diagramas académicos reales extraídos de libros. Responde solo en JSON válido en español.',
                'prompt' => $prompt,
                'images' => $geminiImages,
                'schema' => $schema,
                'extracted_type' => 'Nodo grafo: '.$typeLabel,
                'institution_id' => $state['institution_id'],
                'group_id' => $state['group_id'],
                'user_id' => $state['user_id'],
                'material_id' => $state['source_material_id'],
            ]);
        } catch (\Throwable $error) {
            $state['traces'][] = [
                'node' => 'image_choice',
                'label' => $typeLabel,
                'status' => 'failed',
                'count' => 0,
                'tokens' => 0,
                'error' => $error->getMessage(),
            ];

            return;
        }

        $state['total_tokens'] += $res['total_tokens'];
        $rawItems = is_array($res['data']['items'] ?? null) ? $res['data']['items'] : [];
        $added = 0;

        foreach (array_slice($rawItems, 0, $effectiveCount) as $entry) {
            $stem = QuestionPolicy::singleLine((string) ($entry['prompt_stem'] ?? ''), 320);
            if ($stem === '') {
                continue;
            }
            $correctSlot = (string) ($entry['correct_slot'] ?? array_key_first($loadedImages));
            if (! isset($loadedImages[$correctSlot])) {
                $correctSlot = (string) array_key_first($loadedImages);
            }

            $imageOptions = [];
            $inlineChoices = [];
            foreach ($loadedImages as $slot => $meta) {
                $isCorrect = $slot === $correctSlot;
                $imageOptions[] = [
                    'slot' => $slot,
                    'image_id' => $meta['id'],
                    'page_number' => $meta['page_number'],
                    'filename' => $meta['filename'],
                    'marked_x' => $isCorrect,
                ];
                $inlineChoices[] = "[ ] {$slot} (pág. {$meta['page_number']})";
            }

            $correctMeta = $loadedImages[$correctSlot];
            $explanation = QuestionPolicy::singleLine((string) ($entry['explanation'] ?? ''), 500);

            $state['items'][] = [
                'type' => 'image_choice',
                'type_label' => $typeLabel,
                'topic' => 'Selección visual pág. '.$correctMeta['page_number'],
                'page_ref' => $correctMeta['page_number'],
                'compiled_question' => QuestionPolicy::singleLine($stem.' '.implode(' | ', $inlineChoices), 480),
                'compiled_answer' => QuestionPolicy::singleLine("[X] {$correctSlot} (Figura pág. {$correctMeta['page_number']}: {$correctMeta['filename']}) — {$explanation}", 850),
                'options' => is_array($entry['slot_descriptions'] ?? null) ? $entry['slot_descriptions'] : [],
                'image_options' => $imageOptions,
            ];
            $added++;
        }

        $state['traces'][] = [
            'node' => 'image_choice',
            'label' => $typeLabel,
            'status' => 'succeeded',
            'count' => $added,
            'images_sent' => count($loadedImages),
            'tokens' => $res['total_tokens'],
            'log_id' => $res['log_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>  $sectionTitles
     */
    private function executeScenarioNode(array &$state, string $baseTitle, array $sectionTitles): ?array
    {
        $topicsSummary = $sectionTitles !== [] ? implode(', ', array_slice($sectionTitles, 0, 8)) : "Páginas {$state['page_start']}–{$state['page_end']}";
        $excerpt = mb_substr((string) $state['context_excerpt'], 0, 16000);
        $plan = is_array($state['exam_plan'] ?? null) ? $state['exam_plan'] : [];
        $planSummary = QuestionPolicy::singleLine((string) ($plan['content_summary'] ?? ''), 600);
        $planLine = $planSummary !== '' ? "Núcleo temático del examen: {$planSummary}\n" : '';

        $prompt = <<<PROMPT
Diseña un escenario práctico de evaluación académica basado en "{$state['source_title']}" ({$topicsSummary}).
{$planLine}Reglas:
1. Plantea un caso realista de la disciplina (rol del estudiante, contexto y problema a resolver). PROHIBIDO hablar de editoriales, portafolios comerciales, índices o estructura del libro.
2. Devuelve `body` (máx. 1 200 caracteres) y `goal` (objetivo observable, máx. 350 caracteres).

CONTENIDO DE REFERENCIA:
{$excerpt}
PROMPT;

        try {
            $res = $this->gemini->generateJson([
                'system' => 'Diseñas escenarios de evaluación académica claros y aplicables. Responde en JSON válido en español.',
                'prompt' => $prompt,
                'schema' => [
                    'type' => 'OBJECT',
                    'required' => ['body', 'goal'],
                    'properties' => [
                        'body' => ['type' => 'STRING'],
                        'goal' => ['type' => 'STRING'],
                    ],
                ],
                'extracted_type' => 'Nodo grafo: Escenario de evaluación',
                'institution_id' => $state['institution_id'],
                'group_id' => $state['group_id'],
                'user_id' => $state['user_id'],
                'material_id' => $state['source_material_id'],
            ]);
        } catch (\Throwable) {
            return null;
        }

        $state['total_tokens'] += $res['total_tokens'];
        $scenarioBody = trim((string) ($res['data']['body'] ?? ''));
        $goal = trim((string) ($res['data']['goal'] ?? ''));
        if ($scenarioBody === '') {
            return null;
        }

        return ['body' => $scenarioBody, 'goal' => $goal];
    }
}
