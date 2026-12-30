import asyncio
import unittest
from unittest.mock import AsyncMock, patch

import httpx
from fastapi import HTTPException
from google.genai.errors import ClientError, ServerError

from app.infrastructure import circuits, elevenlabs, llm
from app.infrastructure.circuits import ProviderCircuit


class ProviderCircuitTest(unittest.IsolatedAsyncioTestCase):
    def setUp(self):
        self.now = 0
        self.circuit = ProviderCircuit("Gemini", 2, 60, lambda: self.now)

    def fail_once(self):
        with self.assertRaises(TimeoutError), self.circuit.call():
            raise TimeoutError

    def blocked(self):
        with self.assertRaises(HTTPException) as caught, self.circuit.call():
            self.fail("No call should reach the provider")
        self.assertEqual(caught.exception.status_code, 503)

    def test_success_resets_count_and_invalid_input_does_not_trip(self):
        self.fail_once()
        with self.circuit.call():
            pass
        for _ in range(3):
            with self.assertRaises(ClientError), self.circuit.call():
                raise ClientError(400, {})
        self.fail_once()
        with self.circuit.call():
            pass

    def test_late_success_does_not_close_and_only_one_probe_can_run(self):
        with self.circuit.call():
            self.fail_once()
            self.fail_once()
        self.now = 59
        self.blocked()
        self.now = 60
        with self.circuit.call():
            self.blocked()
        with self.circuit.call():
            pass

    def test_failed_probe_restarts_cooldown_and_cancelled_probe_releases_slot(self):
        self.fail_once()
        self.fail_once()
        self.now = 60
        self.fail_once()
        self.now = 119
        self.blocked()
        self.now = 120
        with self.assertRaises(asyncio.CancelledError), self.circuit.call():
            raise asyncio.CancelledError
        with self.circuit.call():
            pass

    @patch.dict("os.environ", ELEVENLABS_API_KEY="test")
    async def test_wrapped_gemini_errors_block_only_gemini(self):
        model = AsyncMock()
        async def unavailable(*args):
            try:
                raise ServerError(503, {})
            except ServerError as exc:
                raise RuntimeError("wrapped") from exc

        model.ainvoke.side_effect = unavailable
        with patch.object(circuits, "gemini", self.circuit):
            for _ in range(2):
                with self.assertRaises(RuntimeError):
                    await llm.invoke(model, [])
            with self.assertRaises(HTTPException):
                await llm.invoke(model, [])
            self.assertEqual(model.ainvoke.await_count, 2)
            response = httpx.Response(200, json={"ok": True}, request=httpx.Request("GET", "https://test.invalid"))
            with patch.object(httpx.AsyncClient, "request", return_value=response):
                self.assertEqual(await elevenlabs.eleven("test"), {"ok": True})

    @patch.dict("os.environ", ELEVENLABS_API_KEY="test")
    async def test_voice_rate_limit_opens_voice_only(self):
        circuit = ProviderCircuit("ElevenLabs", 1, 60)
        response = httpx.Response(429, request=httpx.Request("GET", "https://test.invalid"))
        with patch.object(circuits, "elevenlabs", circuit), patch.object(
            httpx.AsyncClient, "request", return_value=response
        ) as request:
            for status in (502, 503):
                with self.assertRaises(HTTPException) as caught:
                    await elevenlabs.eleven("test")
                self.assertEqual(caught.exception.status_code, status)
            request.assert_awaited_once()
            model = AsyncMock()
            model.ainvoke.return_value = "ok"
            self.assertEqual(await llm.invoke(model, []), "ok")
