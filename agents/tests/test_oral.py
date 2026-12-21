import unittest
from unittest.mock import AsyncMock, patch

from fastapi import HTTPException

from app.api import oral as oral_api
from app.domain.oral import Exam, Session
from app.infrastructure import elevenlabs
from app.main import app


class OralAgentTest(unittest.IsolatedAsyncioTestCase):
    @patch.dict("os.environ", ELEVENLABS_AGENT_ID="base")
    @patch("app.infrastructure.elevenlabs.eleven", new_callable=AsyncMock)
    async def test_branch_and_private_grading(self, api):
        api.side_effect = [
            {
                "conversation_config": elevenlabs.configuration("tool")["conversation_config"],
                "version_id": "v",
            },
            {"id": "doc"},
            {"created_branch_id": "branch"},
            {"signed_url": "wss://demo"},
        ]
        exam = Exam(
            key="a" * 32,
            scenario="contexto",
            syllabus="tema",
            questions=["Pregunta"],
            expected=["solución privada"],
            rubric="criterio",
            document="contenido",
        )
        result = await oral_api.session(Session(exam=exam))
        self.assertEqual(result["branch_id"], "branch")
        self.assertEqual(api.call_args.kwargs["params"]["branch_id"], "branch")
        config = api.call_args_list[2].kwargs["payload"]
        self.assertNotIn("solución privada", str(config["conversation_config"]))
        self.assertIn("solución privada", str(config["platform_settings"]))
        self.assertEqual(api.call_args_list[1].kwargs["payload"]["text"], "contenido")

    @patch.dict("os.environ", ELEVENLABS_AGENT_ID="base")
    @patch("app.infrastructure.elevenlabs.eleven", new_callable=AsyncMock)
    async def test_transcript_binding(self, api):
        api.return_value = {
            "agent_id": "base",
            "status": "done",
            "conversation_initiation_client_data": {
                "dynamic_variables": {"oral_binding": "ok"}
            },
            "transcript": [
                {"role": "user", "time_in_call_secs": 9, "message": "Respuesta"},
                {"role": "user", "message": "[PORTAL] siguiente"},
            ],
        }
        with self.assertRaises(HTTPException):
            await oral_api.transcript("id", "wrong")
        self.assertEqual(
            (await oral_api.transcript("id", "ok"))["entries"],
            [{"at": 9, "text": "Respuesta"}],
        )

    def test_fastapi_routes_preserve_external_contract(self):
        paths = set(app.openapi()["paths"].keys())
        self.assertTrue(
            {
                "/provision",
                "/session",
                "/transcript/{conversation_id}",
                "/graph/topology",
                "/graph/questions",
                "/graph/threads/{thread_id}",
                "/graph/study-plan/topology",
                "/graph/study-plan/overview",
                "/graph/study-plan/turn",
                "/graph/study-plan/threads/{thread_id}",
            }.issubset(paths)
        )
