import unittest
from unittest.mock import AsyncMock, MagicMock, patch

from app.api import study_plan as study_plan_api
from app.domain.study_plan import (
    BookImageInput,
    BookOverviewOutput,
    BookSectionInput,
    ErcaPhase,
    ErcaStudyPlanOutput,
    ScopeSummaryOutput,
    StudyDocumentOutput,
    StudyDocumentSection,
    StudyPlanOverviewRequest,
    StudyPlanTurnRequest,
    TurnIntentOutput,
)
from app.graphs.study_plan import graph as study_plan_graph


class StudyPlanGraphTest(unittest.IsolatedAsyncioTestCase):
    def test_topology_contains_all_conversational_nodes(self):
        drawable = study_plan_graph.get_graph()
        expected = {
            "generate_book_overview",
            "classify_turn",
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
                    elif "no me parece" in prompt_lower and "plan erca actual generado: no" in prompt_lower:
                        parsed = TurnIntentOutput(
                            intent="revise_summary",
                            feedback="Enfócate más en la condensación.",
                        )
                    elif "sí, genera el plan" in prompt_lower:
                        parsed = TurnIntentOutput(intent="approve_summary")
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
                    is_rev = "Enfócate más en la condensación" in prompt_text
                    parsed = ScopeSummaryOutput(
                        scope_label="Págs. 10–20 · Ciclo del agua",
                        key_topics=["Evaporación", "Condensación"],
                        summary_text=(
                            "Resumen refinado con énfasis en condensación."
                            if is_rev
                            else "Resumen inicial de evaporación y precipitación."
                        ),
                        assistant_message="Aquí tienes el resumen. ¿Te parece bien para generar el plan ERCA?",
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
                                development=(
                                    "Los estudiantes realizan un experimento grupal con vapor de agua y un vaso frío para observar la condensación."
                                    if is_rev
                                    else "Los estudiantes comparten situaciones cotidianas relacionadas con la lluvia y el rocío."
                                ),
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
                    parsed = StudyDocumentOutput(
                        document_kind="exam",
                        title="Evaluación escrita: El Ciclo del Agua",
                        subtitle="Unidad 1 · Ciencias Naturales",
                        subject_area="Ciencias Naturales",
                        estimated_duration="40 minutos",
                        general_instructions="Lee cada consigna con atención y responde con claridad.",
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
                        assistant_message="Tu prueba imprimible quedó lista para descargar en PDF o Word.",
                    )
                else:
                    raise AssertionError(f"Schema inesperado: {schema_cls}")
                return {"raw": raw_msg, "parsed": parsed}

            runner.ainvoke = AsyncMock(side_effect=_fake_ainvoke)
            return runner

        fake_llm = MagicMock()
        fake_llm.with_structured_output.side_effect = make_structured_mock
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

        # 3. Portal fetches chunks and calls turn with resolved_scope=True -> summary generated
        t1_sum = await study_plan_api.run_study_plan_turn(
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
        self.assertEqual(t1_sum["stage"], "awaiting_summary_approval")
        self.assertIn("Resumen inicial", t1_sum["scope_summary"])

        # 4. User refutes summary
        t2 = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="awaiting_summary_approval",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                scope_summary=t1_sum["scope_summary"],
                slice_excerpt="[Página 10] Evaporación y condensación.",
                user_message="No me parece, enfócate más en la condensación.",
                thread_id=thread_id,
            )
        )
        self.assertEqual(t2["stage"], "awaiting_summary_approval")
        self.assertIn("énfasis en condensación", t2["scope_summary"])

        # 5. User approves summary -> ERCA plan generated
        t3 = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="awaiting_summary_approval",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                scope_summary=t2["scope_summary"],
                slice_excerpt="[Página 10] Evaporación y condensación.",
                user_message="Sí, genera el plan ERCA.",
                thread_id=thread_id,
            )
        )
        self.assertEqual(t3["stage"], "plan_generated")
        self.assertTrue(t3["plan_updated"])
        self.assertEqual(len(t3["plan_json"]["phases"]), 4)
        self.assertIn("PLAN DE ESTUDIO:", t3["assistant_message"])
        self.assertIn("Experiencia (20 minutos)", t3["assistant_message"])
        self.assertIn("Aplicación (25 minutos)", t3["assistant_message"])
        self.assertNotIn("•", t3["assistant_message"])
        self.assertNotIn("Evidencia:", t3["assistant_message"])
        self.assertNotIn("Pág.", t3["assistant_message"])

        # 6. User refutes generated ERCA plan -> refined v2
        t4 = await study_plan_api.run_study_plan_turn(
            StudyPlanTurnRequest(
                material_id=1,
                book_title="Ciencias 8vo",
                stage="plan_generated",
                page_count=40,
                sections=sections,
                page_start=10,
                page_end=20,
                scope_summary=t2["scope_summary"],
                slice_excerpt="[Página 10] Evaporación y condensación.",
                current_plan=t3["plan_json"],
                user_message="Cambia la fase de Experiencia por un experimento grupal.",
                thread_id=thread_id,
            )
        )
        self.assertTrue(t4["plan_updated"])
        self.assertIn("experimento grupal", t4["plan_json"]["phases"][0]["development"])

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
                scope_summary=t2["scope_summary"],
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
        self.assertIn("DOCUMENTO GENERADO", t5["assistant_message"])
