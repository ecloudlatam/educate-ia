import unittest
from unittest.mock import AsyncMock, MagicMock, patch

from app.api import study_plan as study_plan_api
from app.domain.study_plan import (
    BookImageInput,
    BookOverviewOutput,
    BookSectionInput,
    ErcaPhase,
    ErcaStudyPlanOutput,
    EvidenceReview,
    ScopeSummaryOutput,
    StudyDocumentOutput,
    StudyDocumentSection,
    StudyDocumentTableRow,
    StudyPlanOverviewRequest,
    StudyPlanTurnRequest,
    TurnIntentOutput,
)
from app.graphs.study_plan import graph as study_plan_graph


class StudyPlanGraphTest(unittest.IsolatedAsyncioTestCase):
    async def test_adaptive_turns_bypass_plan_mutations(self):
        prompts: list[str] = []

        async def _fake_invoke(model, messages):
            prompt = str(messages[-1].content)
            prompts.append(prompt)
            if '"borrador":' in prompt:
                return {
                    "parsed": EvidenceReview(
                        relevant=True,
                        grounded=True,
                        answers_question=True,
                        pages=[2],
                        keywords="",
                    ),
                    "raw": MagicMock(usage_metadata={"input_tokens": 10, "output_tokens": 5, "total_tokens": 15}),
                }
            return MagicMock(content="Respuesta", usage_metadata={"input_tokens": 20, "output_tokens": 10, "total_tokens": 30})

        with patch("app.graphs.study_plan.nodes.llm_infra.build_llm"), patch(
            "app.graphs.study_plan.nodes.llm_infra.invoke", side_effect=_fake_invoke
        ) as invoke:
            for route in ("history", "single", "multi"):
                prompts.clear()
                response = await study_plan_api.run_study_plan_turn(StudyPlanTurnRequest(
                    material_id=1, book_title="Libro", user_message="Consulta",
                    history=[{"role": "assistant", "content": "Anterior"}],
                    slice_excerpt="[PDF pág. 2] Fuente de prueba", retrieval=route,
                ))
                self.assertEqual("Fuente de prueba" in prompts[0], route != "history")
                self.assertIn("Respuesta", response["assistant_message"])
                self.assertFalse(response["plan_updated"])
                self.assertTrue(response["traces"])
                if route != "history":
                    self.assertTrue(response["review_passed"])
                    self.assertIn("Páginas del PDF: 2", response["assistant_message"])
            # 1 call for history + 2 calls each for single and multi (answer + verify)
            self.assertEqual(invoke.call_count, 5)

    async def test_reviewed_answer_hides_ungrounded_draft_and_returns_retry_keywords(self):
        async def _fake_invoke(model, messages):
            prompt = str(messages[-1].content)
            if '"borrador":' in prompt:
                return {
                    "parsed": EvidenceReview(
                        relevant=True,
                        grounded=False,
                        answers_question=False,
                        pages=[2],
                        keywords="fotosíntesis clorofila",
                    ),
                    "raw": MagicMock(usage_metadata={"input_tokens": 10, "output_tokens": 5, "total_tokens": 15}),
                }
            return MagicMock(content="Borrador inventado", usage_metadata={"input_tokens": 15, "output_tokens": 5, "total_tokens": 20})

        with patch("app.graphs.study_plan.nodes.llm_infra.build_llm"), patch(
            "app.graphs.study_plan.nodes.llm_infra.invoke", side_effect=_fake_invoke
        ):
            response = await study_plan_api.run_study_plan_turn(StudyPlanTurnRequest(
                material_id=1, book_title="Libro", user_message="¿Qué dice?",
                slice_excerpt="[PDF pág. 2] Texto parcial", retrieval="single",
            ))
            self.assertFalse(response["review_passed"])
            self.assertEqual(response["retry_keywords"], "fotosíntesis clorofila")
            self.assertNotIn("Borrador inventado", response["assistant_message"])
            self.assertIn("No encontré evidencia suficiente", response["assistant_message"])

    def test_topology_contains_all_conversational_nodes(self):
        drawable = study_plan_graph.get_graph()
        expected = {
            "generate_book_overview",
            "classify_turn",
            "safety_confidence_gate",
            "request_scope_chunks",
            "summarize_slice",
            "generate_erca_plan",
            "revise_erca_plan",
            "generate_document",
            "answer_conversation",
        }
        self.assertTrue(expected.issubset(set(drawable.nodes.keys())))

    @patch("app.infrastructure.llm.build_llm")
    async def test_full_erca_conversational_flow_with_refutation_loop(self, build_llm):
        def make_structured_mock(schema_cls, include_raw=True):
            runner = MagicMock()
            raw_msg = MagicMock()
            raw_msg.usage_metadata = {"input_tokens": 120, "output_tokens": 60, "total_tokens": 180}

            async def _fake_ainvoke(messages):
                prompt_text = str(messages[-1].content)
                prompt_lower = prompt_text.lower()
                if schema_cls is BookOverviewOutput:
                    parsed = BookOverviewOutput(
                        subject_area="Ciencias Naturales",
                        description="Explora el ciclo del agua, ecosistemas y energía.",
                        welcome_message="Este libro trata sobre Ciencias Naturales. ¿Qué unidad o páginas deseas planificar?",
                    )
                elif schema_cls is TurnIntentOutput:
                    if "páginas 10 a 20" in prompt_lower:
                        parsed = TurnIntentOutput(intent="select_scope", page_start=10, page_end=20)
                    elif "que enfoque" in prompt_lower:
                        # Simulate LLM misclassifying a short question as revise_plan; guard must force question
                        parsed = TurnIntentOutput(intent="revise_plan", feedback="que enfoque")
                    elif "genera el pdf del plan" in prompt_lower:
                        parsed = TurnIntentOutput(intent="question", reply="")
                    elif "sí, estoy de acuerdo" in prompt_lower:
                        # Even if LLM outputs approve_summary or question, confirming an existing ERCA plan must generate the Word plan
                        parsed = TurnIntentOutput(intent="approve_summary", reply="")
                    elif "genera una prueba pdf" in prompt_lower:
                        parsed = TurnIntentOutput(
                            intent="generate_document",
                            document_kind="exam",
                            feedback="Genera una prueba corta imprimible sobre el ciclo del agua.",
                        )
                    else:
                        parsed = TurnIntentOutput(
                            intent="revise_plan",
                            feedback="Cambia la fase de Experiencia por un experimento grupal.",
                        )
                elif schema_cls is ScopeSummaryOutput:
                    parsed = ScopeSummaryOutput(
                        scope_label="Págs. 10–20 · Ciclo del agua",
                        key_topics=["Evaporación", "Condensación"],
                        summary_text="Resumen de evaporación y condensación del agua.",
                        assistant_message="Resumen listo.",
                    )
                elif schema_cls is ErcaStudyPlanOutput:
                    is_rev = "experimento grupal" in prompt_text
                    parsed = ErcaStudyPlanOutput(
                        title="El Ciclo del Agua",
                        methodology="ERCA",
                        subject_area="Ciencias Naturales",
                        estimated_duration="90 minutos",
                        learning_objectives="Comprender las fases del ciclo del agua y su influencia en el entorno natural.",
                        phases=[
                            ErcaPhase(
                                phase="Experiencia",
                                objective="Activar los conocimientos previos del estudiante sobre los estados del agua.",
                                duration_minutes=20,
                                teacher_script="Buenos días, hoy descubriremos cómo el agua viaja desde los ríos hasta las nubes.",
                                teacher_explanation="El ciclo del agua describe el movimiento continuo del agua en la naturaleza.",
                                worked_example="Ejemplo resuelto: al hervir agua en casa, el vapor sube (evaporación) y en la tapa fría forma gotitas (condensación).",
                                development=(
                                    "Los estudiantes realizan un experimento grupal con vapor de agua y un vaso frío para observar la condensación."
                                    if is_rev
                                    else "Los estudiantes comparten situaciones cotidianas relacionadas con la lluvia y el rocío."
                                ),
                                resources="Vaso frío, agua tibia y pizarra.",
                            ),
                            ErcaPhase(
                                phase="Reflexión",
                                objective="Analizar las causas de los cambios de estado del agua.",
                                duration_minutes=15,
                                development="Se guía un diálogo abierto para contrastar las observaciones iniciales y formular hipótesis.",
                            ),
                            ErcaPhase(
                                phase="Conceptualización",
                                objective="Formalizar las etapas del ciclo hidrológico.",
                                duration_minutes=30,
                                development="El docente explica evaporación, condensación y precipitación integrando los aportes de la clase.",
                            ),
                            ErcaPhase(
                                phase="Aplicación",
                                objective="Transferir el conocimiento a un problema ambiental cercano.",
                                duration_minutes=25,
                                development="Los estudiantes redactan una propuesta breve para explicar cómo afecta la sequía a su comunidad.",
                            ),
                        ],
                        assessment_strategy="Se evaluará la participación reflexiva y la coherencia de la explicación escrita final.",
                        assistant_message="Indícame si deseas ajustar alguna fase de la planificación.",
                    )
                elif schema_cls is StudyDocumentOutput:
                    is_plan_doc = "tipo de documento solicitado: study_plan_doc" in prompt_lower
                    parsed = StudyDocumentOutput(
                        document_kind="study_plan_doc" if is_plan_doc else "exam",
                        title="Plan ERCA Word: El Ciclo del Agua" if is_plan_doc else "Evaluación escrita: El Ciclo del Agua",
                        subtitle="Unidad 1 · Ciencias Naturales",
                        subject_area="Ciencias Naturales",
                        estimated_duration="40 minutos",
                        general_instructions="Lee cada consigna con atención y responde con claridad.",
                        table_rows=(
                            [
                                StudyDocumentTableRow(
                                    phase_or_label="Experiencia (20 min)",
                                    objective="Activar saberes previos sobre el agua.",
                                    content_and_explanation="Explicar con ejemplos cotidianos de lluvia y vapor, seguido de experimento grupal.",
                                    resources_and_assessment="Vaso frío, agua tibia, observación directa.",
                                )
                            ]
                            if is_plan_doc
                            else []
                        ),
                        sections=[
                            StudyDocumentSection(
                                heading="Parte I · Comprensión conceptual",
                                instructions="Responde con base en el diagrama.",
                                body="Observa las transformaciones del agua en la naturaleza.",
                                items=[
                                    "1. Explica con tus palabras qué ocurre durante la condensación.",
                                    "2. Menciona dos factores que aceleran la evaporación.",
                                ],
                                image_ids=[42, 9999],
                                answer_key=[
                                    "1. El vapor de agua se enfría y pasa a estado líquido.",
                                    "2. Temperatura y viento.",
                                ],
                            )
                        ],
                        teacher_notes="Cada pregunta vale 5 puntos.",
                        assistant_message="Tu documento imprimible quedó listo para descargar en PDF o Word.",
                    )
                else:
                    raise AssertionError(f"Schema inesperado: {schema_cls}")
                return {"raw": raw_msg, "parsed": parsed}

            runner.ainvoke = AsyncMock(side_effect=_fake_ainvoke)
            return runner

        fake_llm = MagicMock()
        fake_llm.with_structured_output.side_effect = make_structured_mock
        clarification_msg = MagicMock()
        clarification_msg.content = "El enfoque pedagógico ERCA parte de la experiencia cotidiana con el agua para llegar a la aplicación comunitaria."
        clarification_msg.usage_metadata = {"input_tokens": 90, "output_tokens": 35, "total_tokens": 125}
        fake_llm.ainvoke = AsyncMock(return_value=clarification_msg)
        build_llm.return_value = fake_llm

        sections = [BookSectionInput(id=1, title="Unidad 1: El agua", page_start=10, page_end=20)]
        thread_id = "study-plan-test-1"

        # 1. Book overview
        ov = await study_plan_api.run_study_plan_overview(
            StudyPlanOverviewRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                page_count=40,
                sections=sections,
                sample_excerpt="[Página 10] El ciclo del agua...",
                thread_id=thread_id,
            )
        )
        self.assertEqual(ov["stage"], "awaiting_scope")
        self.assertIn("Ciencias Naturales", ov["book_summary"])

        # 2. User selects page range -> graph returns fetch_scope
        t1 = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="awaiting_scope",
                page_count=40,
                sections=sections,
                user_message="Quiero trabajar de las páginas 10 a 20",
                thread_id=thread_id,
            )
        )
        self.assertEqual(t1["action"], "fetch_scope")
        self.assertEqual(t1["page_start"], 10)
        self.assertEqual(t1["page_end"], 20)

        # 3. Portal fetches chunks -> graph summarizes AND immediately presents the full ERCA proposal!
        t3 = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="awaiting_scope",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                slice_excerpt="[Página 10] Evaporación y condensación.",
                user_message="Quiero trabajar de las páginas 10 a 20",
                resolved_scope=True,
                thread_id=thread_id,
            )
        )
        self.assertEqual(t3["stage"], "plan_generated")
        self.assertTrue(t3["plan_updated"])
        self.assertIn("evaporación y condensación", t3["scope_summary"].lower())
        self.assertEqual(len(t3["plan_json"]["phases"]), 4)
        self.assertIn("PLAN DE ESTUDIO:", t3["assistant_message"])
        self.assertIn("Guion para el docente (listo para leer):", t3["assistant_message"])
        self.assertIn("Ejemplo / ejercicio resuelto:", t3["assistant_message"])
        self.assertIn("Experiencia (20 minutos)", t3["assistant_message"])
        self.assertIn("Aplicación (25 minutos)", t3["assistant_message"])
        self.assertNotIn("•", t3["assistant_message"])
        self.assertNotIn("Evidencia:", t3["assistant_message"])
        self.assertNotIn("Pág.", t3["assistant_message"])

        # 4. Short clarification question ("que enfoque") routes to answer_conversation without overwriting plan
        tq = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="plan_generated",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                scope_summary=t3["scope_summary"],
                slice_excerpt="[Página 10] Evaporación y condensación.",
                current_plan=t3["plan_json"],
                user_message="que enfoque",
                thread_id=thread_id,
            )
        )
        self.assertEqual(tq["intent"], "question")
        self.assertFalse(tq["plan_updated"])
        self.assertIn("enfoque pedagógico ERCA", tq["assistant_message"])

        # 5. User refutes generated ERCA plan -> refined v2
        t4 = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="plan_generated",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                scope_summary=t3["scope_summary"],
                slice_excerpt="[Página 10] Evaporación y condensación.",
                current_plan=t3["plan_json"],
                user_message="Cambia la fase de Experiencia por un experimento grupal.",
                thread_id=thread_id,
            )
        )
        self.assertTrue(t4["plan_updated"])
        self.assertIn("experimento grupal", t4["plan_json"]["phases"][0]["development"])

        # 6. Natural user confirmation in chat (without saying 'Word' or clicking buttons) generates study_plan_doc Word
        t_confirm_word = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="plan_generated",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                scope_summary=t3["scope_summary"],
                slice_excerpt="[Página 10] Evaporación y condensación.",
                current_plan=t4["plan_json"],
                user_message="Sí, estoy de acuerdo, adelante",
                thread_id=thread_id,
            )
        )
        self.assertEqual(t_confirm_word["intent"], "generate_document")
        self.assertTrue(t_confirm_word["document_updated"])
        self.assertEqual(t_confirm_word["generated_document"]["document_kind"], "study_plan_doc")
        self.assertGreaterEqual(len(t_confirm_word["generated_document"]["table_rows"]), 1)

        # 7. Direct PDF/Word request for study plan routes immediately to generate_document (study_plan_doc)
        t_doc_plan = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="plan_generated",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                scope_summary=t3["scope_summary"],
                slice_excerpt="[Página 10] Evaporación y condensación.",
                current_plan=t4["plan_json"],
                user_message="Genera el PDF del plan de estudio",
                thread_id=thread_id,
            )
        )
        self.assertTrue(t_doc_plan["document_updated"])
        self.assertEqual(t_doc_plan["generated_document"]["document_kind"], "study_plan_doc")
        self.assertGreaterEqual(len(t_doc_plan["generated_document"]["table_rows"]), 1)

        # 7. User requests a printable exam document -> dedicated generate_document node runs and filters image IDs
        t5 = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="plan_generated",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                scope_summary=t3["scope_summary"],
                slice_excerpt="[Página 10] Evaporación y condensación.",
                current_plan=t4["plan_json"],
                available_images=[BookImageInput(id=42, page_number=10, caption="Diagrama del ciclo del agua")],
                user_message="Genera una prueba PDF para los estudiantes.",
                thread_id=thread_id,
            )
        )
        self.assertTrue(t5["document_updated"])
        self.assertFalse(t5["plan_updated"])
        self.assertEqual(t5["generated_document"]["document_kind"], "exam")
        self.assertEqual(t5["generated_document"]["sections"][0]["image_ids"], [42])
        self.assertIn("DOCUMENTO WORD GENERADO", t5["assistant_message"])

    @patch("app.infrastructure.typesafe_gate.build_classifier")
    @patch("app.infrastructure.llm.build_llm")
    async def test_typesafe_safety_gate_blocks_low_confidence_and_refuse_and_allows_high_confidence_run(
        self, build_llm, build_classifier
    ):
        from langchain_typesafe import ChoiceAnswer, ClassifierResponse

        def make_structured_mock(schema_cls, include_raw=True):
            runner = MagicMock()
            raw_msg = MagicMock()
            raw_msg.usage_metadata = {"input_tokens": 50, "output_tokens": 25, "total_tokens": 75}

            async def _fake_ainvoke(messages):
                if schema_cls is TurnIntentOutput:
                    # LLM proposes revise_plan even for an ambiguous message
                    parsed = TurnIntentOutput(intent="revise_plan", feedback="hmm no se")
                elif schema_cls is ErcaStudyPlanOutput:
                    parsed = ErcaStudyPlanOutput(
                        title="Plan Revisado",
                        methodology="ERCA",
                        subject_area="Lengua",
                        estimated_duration="60 minutos",
                        learning_objectives="Dominar los amorfinos.",
                        phases=[
                            ErcaPhase(phase="Experiencia", objective="Escuchar amorfinos", duration_minutes=15, teacher_script="Escuchemos este amorfino.", worked_example="Amorfino completo de ejemplo.", development="Lectura en voz alta."),
                            ErcaPhase(phase="Reflexión", objective="Analizar rima", duration_minutes=15, development="Preguntas guía."),
                            ErcaPhase(phase="Conceptualización", objective="Definir estructura", duration_minutes=15, development="Explicación en pizarra."),
                            ErcaPhase(phase="Aplicación", objective="Crear un amorfino", duration_minutes=15, development="Práctica grupal."),
                        ],
                        assessment_strategy="Rúbrica de recitación.",
                        assistant_message="¿Deseas exportar a Word?",
                    )
                else:
                    raise AssertionError(f"Unexpected schema {schema_cls}")
                return {"raw": raw_msg, "parsed": parsed}

            runner.ainvoke = AsyncMock(side_effect=_fake_ainvoke)
            return runner

        fake_llm = MagicMock()
        fake_llm.with_structured_output.side_effect = make_structured_mock
        clarification_msg = MagicMock()
        clarification_msg.content = "Aclaración segura: dime qué fase específica del amorfino deseas cambiar."
        clarification_msg.usage_metadata = {"input_tokens": 40, "output_tokens": 20, "total_tokens": 60}
        fake_llm.ainvoke = AsyncMock(return_value=clarification_msg)
        build_llm.return_value = fake_llm

        gate_responses = [
            # 1) Low confidence (< 0.75) -> routes to answer_conversation (review/clarify, does NOT mutate plan!)
            ClassifierResponse(
                model="jev-1",
                answers={
                    "intent": ChoiceAnswer(type="choice", choice="revise_plan", probabilities={"revise_plan": 0.55, "question": 0.45}, confidence=0.46),
                    "safety_gate": ChoiceAnswer(type="choice", choice="run", probabilities={"run": 0.6, "review": 0.4}, confidence=0.40),
                },
                usage={"input_tokens": 30, "output_tokens": 5, "total_tokens": 35},
            ),
            # 2) Explicit refuse -> blocks mutation cleanly
            ClassifierResponse(
                model="jev-1",
                answers={
                    "intent": ChoiceAnswer(type="choice", choice="question", probabilities={"question": 0.92, "revise_plan": 0.08}, confidence=0.90),
                    "safety_gate": ChoiceAnswer(type="choice", choice="refuse", probabilities={"refuse": 0.95, "run": 0.05}, confidence=0.92),
                },
                usage={"input_tokens": 30, "output_tokens": 5, "total_tokens": 35},
            ),
            # 3) High confidence run -> executes revise_erca_plan
            ClassifierResponse(
                model="jev-1",
                answers={
                    "intent": ChoiceAnswer(type="choice", choice="revise_plan", probabilities={"revise_plan": 0.96, "question": 0.04}, confidence=0.95),
                    "safety_gate": ChoiceAnswer(type="choice", choice="run", probabilities={"run": 0.97, "review": 0.03}, confidence=0.95),
                },
                usage={"input_tokens": 30, "output_tokens": 5, "total_tokens": 35},
            ),
        ]
        fake_clf = MagicMock()
        fake_clf.ainvoke = AsyncMock(side_effect=gate_responses)
        build_classifier.return_value = fake_clf

        base_req = dict(
            material_id=1,
            book_title="Lengua 6to",
            stage="plan_generated",
            page_count=40,
            sections=[BookSectionInput(id=1, title="Amorfinos", page_start=1, page_end=10)],
            page_start=1,
            page_end=10,
            scope_summary="Amorfinos de la costa ecuatoriana.",
            slice_excerpt="Los amorfinos son coplas populares.",
            current_plan={"title": "Plan Inicial", "phases": []},
            thread_id="study-plan-gate-test",
        )

        with patch.dict("os.environ", {"TYPESAFE_API_KEY": "ts-test-key", "TYPESAFE_CONFIDENCE_THRESHOLD": "0.75"}):
            r1 = await study_plan_api.run_study_plan_turn(StudyPlanTurnRequest(**base_req, user_message="hmm no estoy seguro"))
            self.assertEqual(r1["intent"], "question")
            self.assertFalse(r1["plan_updated"])
            self.assertIn("Aclaración segura", r1["assistant_message"])

            r2 = await study_plan_api.run_study_plan_turn(StudyPlanTurnRequest(**base_req, user_message="no cambies nada todavía"))
            self.assertEqual(r2["gate_decision"], "refuse")
            self.assertEqual(r2["intent"], "question")
            self.assertFalse(r2["plan_updated"])

            r3 = await study_plan_api.run_study_plan_turn(StudyPlanTurnRequest(**base_req, user_message="Cambia la experiencia por recitar un amorfino"))
            self.assertEqual(r3["gate_decision"], "run")
            self.assertTrue(r3["plan_updated"])
            self.assertEqual(r3["plan_json"]["title"], "Plan Revisado")
