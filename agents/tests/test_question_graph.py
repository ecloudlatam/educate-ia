import json
from pathlib import Path
import unittest
from unittest.mock import AsyncMock, MagicMock, patch

from app.api import questions as questions_api
from app.domain.questions import (
    ExamBlueprint,
    GeneratedImageBatch,
    GeneratedImageQuestion,
    GeneratedScenario,
    GeneratedTextBatch,
    GeneratedTextQuestion,
    GraphImageInput,
    NodeAssignment,
    QualityEvaluation,
    QuestionGraphRequest,
    QuestionIssue,
    RefinedQuestion,
    RefinedQuestionBatch,
)
from app.graphs.questions import graph as question_graph_compiled
from app.graphs.questions.sanitizer import clean_and_sample_excerpt


class QuestionGraphTest(unittest.IsolatedAsyncioTestCase):
    def test_langgraph_json_and_compiled_topology_include_all_question_nodes(self):
        agents_dir = Path(__file__).resolve().parent.parent
        manifest = json.loads((agents_dir / "langgraph.json").read_text())
        self.assertEqual(
            manifest["graphs"]["educa_question_graph"],
            "./app/graphs/questions/graph.py:graph",
        )

        root_manifest = json.loads((agents_dir.parent / "langgraph.json").read_text())
        self.assertEqual(
            root_manifest["graphs"]["educa_question_graph"],
            "./agents/app/graphs/questions/graph.py:graph",
        )

        drawable = question_graph_compiled.get_graph()
        expected_nodes = {
            "index_slice",
            "plan_exam",
            "node_multiple_choice",
            "node_open_ended",
            "node_true_false",
            "node_fill_blank",
            "node_matching",
            "node_sequence",
            "node_image_choice",
            "join_questions",
            "evaluate_quality",
            "refine_questions",
            "node_scenario",
            "compile_material",
        }
        self.assertTrue(expected_nodes.issubset(set(drawable.nodes.keys())))
        mermaid = drawable.draw_mermaid()
        self.assertIn("plan_exam", mermaid)
        self.assertIn("evaluate_quality", mermaid)
        self.assertIn("refine_questions", mermaid)
        self.assertIn("node_multiple_choice", mermaid)
        self.assertIn("node_image_choice", mermaid)
        self.assertIn("compile_material", mermaid)

    def test_index_slice_filters_editorial_front_matter_when_academic_content_exists(self):
        raw = (
            "[Página 5 [Introducción / Preliminares]]\n"
            "Portafolio Mentor desarrollado por Maya Ediciones incluye libros de texto oficiales con respuestas y soporte técnico permanente y chatbot.\n\n"
            "[Página 6 [Conoce tu libro]]\n"
            "Página de entrada de bloque: Evaluación diagnóstica y Apertura de unidad.\n\n"
            "[Página 12 [Unidad 1: Comunicación Oral]]\n"
            "La argumentación oral requiere tesis clara, evidencias verificables y contraargumentación respetuosa."
        )
        cleaned, removed = clean_and_sample_excerpt(raw, 52000)
        self.assertEqual(removed, 2)
        self.assertNotIn("Portafolio Mentor", cleaned)
        self.assertNotIn("Página de entrada de bloque", cleaned)
        self.assertIn("argumentación oral", cleaned)

    @patch("app.infrastructure.llm.build_llm")
    async def test_langgraph_executes_parallel_question_nodes_evaluator_and_scenario_with_tokens(self, build_llm):
        captured_prompts = []

        def make_structured_mock(schema_cls, include_raw=True):
            runner = MagicMock()
            raw_msg = MagicMock()
            raw_msg.usage_metadata = {"input_tokens": 300, "output_tokens": 80, "total_tokens": 380}

            if schema_cls is ExamBlueprint:
                parsed = ExamBlueprint(
                    subject_area="Biología Celular · Bioenergética",
                    content_summary="Estudia cómo la mitocondria produce ATP y el rol de la membrana plasmática.",
                    excluded_editorial_notes=["Portafolio Mentor / Maya Ediciones"],
                    learning_objectives=["Explicar la síntesis de ATP"],
                    assignments=[
                        NodeAssignment(
                            question_type="multiple_choice",
                            focus_topics=["Respiración celular y ATP"],
                            cognitive_level="Comprensión",
                            target_pages=[1],
                            guidance="Contextualizar el rol energético celular.",
                        ),
                        NodeAssignment(
                            question_type="true_false",
                            focus_topics=["Permeabilidad selectiva de la membrana"],
                            cognitive_level="Análisis",
                            target_pages=[2],
                            guidance="Incluir afirmaciones conceptuales precisas.",
                        ),
                        NodeAssignment(
                            question_type="image_choice",
                            focus_topics=["Morfología mitocondrial"],
                            cognitive_level="Identificación visual",
                            target_pages=[1],
                            guidance="Usar solo diagramas celulares.",
                        ),
                    ],
                )
            elif schema_cls is GeneratedTextBatch:
                idx = len(captured_prompts)
                parsed = GeneratedTextBatch(
                    items=[
                        GeneratedTextQuestion(
                            topic=f"Tema celular {idx}",
                            page_ref=1,
                            compiled_question=(
                                "¿Qué orgánulo sintetiza ATP mediante respiración celular? A) Mitocondria | B) Ribosoma | C) Lisosoma | D) Núcleo"
                                if idx == 0
                                else "Verdadero o falso: La bicapa fosfolipídica regula de forma selectiva el paso de sustancias."
                            ),
                            compiled_answer="A) Mitocondria (pág. 1)" if idx == 0 else "Verdadero (pág. 2)",
                            options=["A) Mitocondria", "B) Ribosoma", "C) Lisosoma", "D) Núcleo"]
                            if idx == 0
                            else [],
                        )
                    ]
                )
            elif schema_cls is GeneratedImageBatch:
                parsed = GeneratedImageBatch(
                    items=[
                        GeneratedImageQuestion(
                            prompt_stem="Seleccione con una X la figura de la mitocondria:",
                            correct_slot="IMG_1",
                            explanation="Figura extraída de la página 1.",
                            slot_descriptions=["IMG_1: Mitocondria"],
                        )
                    ]
                )
            elif schema_cls is QualityEvaluation:
                parsed = QualityEvaluation(
                    approved=True,
                    overall_score=96,
                    summary="Todas las preguntas cumplen los criterios pedagógicos.",
                    issues=[],
                )
            else:
                parsed = GeneratedScenario(
                    body="Caso práctico sobre metabolismo celular.",
                    goal="Identificar producción de ATP.",
                )

            async def _fake_ainvoke(messages):
                if schema_cls is GeneratedTextBatch:
                    captured_prompts.append(str(messages[-1].content))
                return {"raw": raw_msg, "parsed": parsed}

            runner.ainvoke = AsyncMock(side_effect=_fake_ainvoke)
            return runner

        fake_llm = MagicMock()
        fake_llm.with_structured_output.side_effect = make_structured_mock
        build_llm.return_value = fake_llm

        req = QuestionGraphRequest(
            source_material_id=10,
            source_title="Biología Celular",
            institution_id=1,
            group_id=2,
            user_id=3,
            page_start=1,
            page_end=5,
            section_titles=["Capítulo 1: La Célula"],
            context_excerpt="[Página 1] La mitocondria produce ATP.",
            images=[
                GraphImageInput(
                    id=7,
                    page_number=1,
                    filename="mitocondria.png",
                    mime_type="image/png",
                    data_base64="aGVsbG8=",
                )
            ],
            question_types=["multiple_choice", "true_false", "image_choice"],
            questions_per_type=1,
            create_scenario=True,
            thread_id="thread-bio-approved",
        )

        res = await questions_api.run_question_graph(req)
        self.assertEqual(res["thread_id"], "thread-bio-approved")
        self.assertTrue(res["langsmith_run_id"])
        self.assertIsNotNone(res["exam_plan"])
        self.assertEqual(res["exam_plan"]["subject_area"], "Biología Celular · Bioenergética")
        self.assertEqual(res["revision_rounds"], 0)
        self.assertTrue(res["quality_report"]["approved"])
        self.assertEqual(len(res["items"]), 3)
        self.assertIsNotNone(res["scenario"])
        # plan + 3 question nodes + quality evaluator + scenario = 6 LLM calls
        self.assertEqual(len(res["consumption_logs"]), 6)
        self.assertEqual(res["total_tokens"], 380 * 6)
        self.assertIn("[X] IMG_1", res["compiled_expected"])
        self.assertTrue(any("SUBTEMAS EXCLUSIVOS ASIGNADOS A ESTE NODO" in p for p in captured_prompts))
        self.assertTrue(any("PROHIBIDO contenido editorial" in p for p in captured_prompts))

        thread_state = await questions_api.get_thread_state("thread-bio-approved")
        self.assertEqual(thread_state["thread_id"], "thread-bio-approved")
        self.assertEqual(thread_state["items_count"], 3)
        self.assertEqual(thread_state["revision_rounds"], 0)

    @patch("app.infrastructure.llm.build_llm")
    async def test_quality_loop_refines_flagged_item_and_persists_thread_state(self, build_llm):
        eval_calls = {"count": 0}

        def make_structured_mock(schema_cls, include_raw=True):
            runner = MagicMock()
            raw_msg = MagicMock()
            raw_msg.usage_metadata = {"input_tokens": 100, "output_tokens": 50, "total_tokens": 150}

            async def _fake_ainvoke(messages):
                if schema_cls is ExamBlueprint:
                    parsed = ExamBlueprint(
                        subject_area="Física",
                        content_summary="Leyes de Newton y dinámica.",
                        assignments=[
                            NodeAssignment(
                                question_type="open_ended",
                                focus_topics=["Segunda ley de Newton"],
                                target_pages=[1],
                            )
                        ],
                    )
                elif schema_cls is GeneratedTextBatch:
                    parsed = GeneratedTextBatch(
                        items=[
                            GeneratedTextQuestion(
                                topic="Segunda ley",
                                page_ref=1,
                                compiled_question="¿Qué dice la página 1?",
                                compiled_answer="F = m * a (pág. 1)",
                            )
                        ]
                    )
                elif schema_cls is QualityEvaluation:
                    eval_calls["count"] += 1
                    if eval_calls["count"] == 1:
                        parsed = QualityEvaluation(
                            approved=False,
                            overall_score=45,
                            summary="La pregunta 0 no es autocontenida.",
                            issues=[
                                QuestionIssue(
                                    item_index=0,
                                    reason="Pregunta sobre la página sin explicar el tema.",
                                    fix_instruction="Formular una pregunta autocontenida sobre la segunda ley de Newton.",
                                )
                            ],
                        )
                    else:
                        parsed = QualityEvaluation(
                            approved=True,
                            overall_score=95,
                            summary="Pregunta corregida y aprobada.",
                            issues=[],
                        )
                elif schema_cls is RefinedQuestionBatch:
                    parsed = RefinedQuestionBatch(
                        items=[
                            RefinedQuestion(
                                item_index=0,
                                compiled_question="¿Cómo se relacionan la fuerza neta, la masa y la aceleración según la segunda ley de Newton?",
                                compiled_answer="La fuerza neta es proporcional al producto de la masa por la aceleración: F = m * a (pág. 1).",
                            )
                        ]
                    )
                else:
                    raise AssertionError(f"Schema inesperado: {schema_cls}")
                return {"raw": raw_msg, "parsed": parsed}

            runner.ainvoke = AsyncMock(side_effect=_fake_ainvoke)
            return runner

        fake_llm = MagicMock()
        fake_llm.with_structured_output.side_effect = make_structured_mock
        build_llm.return_value = fake_llm

        req = QuestionGraphRequest(
            source_material_id=22,
            source_title="Física General",
            context_excerpt="[Página 1] La segunda ley de Newton establece que F = m * a.",
            question_types=["open_ended"],
            questions_per_type=1,
            create_scenario=False,
            thread_id="thread-newton-loop",
            max_revisions=2,
        )

        res = await questions_api.run_question_graph(req)
        self.assertEqual(eval_calls["count"], 2)
        self.assertEqual(res["revision_rounds"], 1)
        self.assertTrue(res["quality_report"]["approved"])
        self.assertIn("segunda ley de Newton", res["compiled_body"])
        self.assertNotIn("¿Qué dice la página 1?", res["compiled_body"])

        thread_state = await questions_api.get_thread_state("thread-newton-loop")
        self.assertEqual(thread_state["revision_rounds"], 1)
        self.assertTrue(thread_state["quality_report"]["approved"])
