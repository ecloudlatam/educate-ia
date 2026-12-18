import json
from pathlib import Path
import unittest
from unittest.mock import AsyncMock, MagicMock, patch

import main
import question_graph


class AgentTest(unittest.IsolatedAsyncioTestCase):
    @patch.dict("os.environ", ELEVENLABS_AGENT_ID="base")
    @patch("main.eleven", new_callable=AsyncMock)
    async def test_branch_and_private_grading(self, api):
        api.side_effect = [
            {"conversation_config": main.configuration("tool")["conversation_config"], "version_id": "v"},
            {"id": "doc"}, {"created_branch_id": "branch"}, {"signed_url": "wss://demo"},
        ]
        exam = main.Exam(key="a"*32, scenario="contexto", syllabus="tema", questions=["Pregunta"],
                         expected=["solución privada"], rubric="criterio", document="contenido")
        result = await main.session(main.Session(exam=exam))
        self.assertEqual(result["branch_id"], "branch")
        self.assertEqual(api.call_args.kwargs["params"]["branch_id"], "branch")
        config = api.call_args_list[2].kwargs["payload"]
        self.assertNotIn("solución privada", str(config["conversation_config"]))
        self.assertIn("solución privada", str(config["platform_settings"]))
        self.assertEqual(api.call_args_list[1].kwargs["payload"]["text"],"contenido")

    @patch.dict("os.environ", ELEVENLABS_AGENT_ID="base")
    @patch("main.eleven", new_callable=AsyncMock)
    async def test_transcript_binding(self, api):
        api.return_value = {"agent_id":"base","status":"done","conversation_initiation_client_data":{
            "dynamic_variables":{"oral_binding":"ok"}},"transcript":[
            {"role":"user","time_in_call_secs":9,"message":"Respuesta"},
            {"role":"user","message":"[PORTAL] siguiente"}]}
        with self.assertRaises(main.HTTPException):
            await main.transcript("id","wrong")
        self.assertEqual((await main.transcript("id","ok"))["entries"],[{"at":9,"text":"Respuesta"}])

    def test_langgraph_json_and_compiled_topology_include_all_question_nodes(self):
        manifest = json.loads((Path(__file__).parent / "langgraph.json").read_text())
        self.assertEqual(manifest["graphs"]["educa_question_graph"], "./question_graph.py:graph")

        root_manifest = json.loads((Path(__file__).parent.parent / "langgraph.json").read_text())
        self.assertEqual(
            root_manifest["graphs"]["educa_question_graph"], "./agents/question_graph.py:graph"
        )

        drawable = question_graph.graph.get_graph()
        expected_nodes = {
            "index_slice",
            "node_multiple_choice",
            "node_open_ended",
            "node_true_false",
            "node_fill_blank",
            "node_matching",
            "node_sequence",
            "node_image_choice",
            "join_questions",
            "node_scenario",
            "compile_material",
        }
        self.assertTrue(expected_nodes.issubset(set(drawable.nodes.keys())))
        mermaid = drawable.draw_mermaid()
        self.assertIn("node_multiple_choice", mermaid)
        self.assertIn("node_image_choice", mermaid)
        self.assertIn("compile_material", mermaid)

    @patch("question_graph._build_llm")
    async def test_langgraph_executes_parallel_question_nodes_and_scenario_with_tokens(self, build_llm):
        def make_structured_mock(schema_cls, include_raw=True):
            runner = MagicMock()
            raw_msg = MagicMock()
            raw_msg.usage_metadata = {"input_tokens": 300, "output_tokens": 80, "total_tokens": 380}

            if schema_cls is question_graph.GeneratedTextBatch:
                parsed = question_graph.GeneratedTextBatch(
                    items=[
                        question_graph.GeneratedTextQuestion(
                            topic="Mitocondria",
                            page_ref=1,
                            compiled_question="¿Qué produce la mitocondria? A) ATP | B) ADN | C) Agua | D) Sal",
                            compiled_answer="A) ATP (pág. 1)",
                            options=["A) ATP", "B) ADN", "C) Agua", "D) Sal"],
                        )
                    ]
                )
            elif schema_cls is question_graph.GeneratedImageBatch:
                parsed = question_graph.GeneratedImageBatch(
                    items=[
                        question_graph.GeneratedImageQuestion(
                            prompt_stem="Seleccione con una X la figura de la mitocondria:",
                            correct_slot="IMG_1",
                            explanation="Figura extraída de la página 1.",
                            slot_descriptions=["IMG_1: Mitocondria"],
                        )
                    ]
                )
            else:
                parsed = question_graph.GeneratedScenario(
                    body="Caso práctico sobre metabolismo celular.",
                    goal="Identificar producción de ATP.",
                )

            runner.ainvoke = AsyncMock(return_value={"raw": raw_msg, "parsed": parsed})
            return runner

        fake_llm = MagicMock()
        fake_llm.with_structured_output.side_effect = make_structured_mock
        build_llm.return_value = fake_llm

        req = main.QuestionGraphRequest(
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
                main.GraphImageInput(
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
        )

        res = await main.run_question_graph(req)
        self.assertTrue(res["langsmith_run_id"])
        self.assertEqual(len(res["items"]), 3)
        self.assertIsNotNone(res["scenario"])
        self.assertEqual(len(res["consumption_logs"]), 4)
        self.assertEqual(res["total_tokens"], 380 * 4)
        self.assertIn("[X] IMG_1", res["compiled_expected"])
