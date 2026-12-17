import unittest
from unittest.mock import patch, AsyncMock
import main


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
