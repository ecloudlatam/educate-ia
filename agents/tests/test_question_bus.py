import json
import time
from unittest import IsolatedAsyncioTestCase
from unittest.mock import AsyncMock, MagicMock, patch
from uuid import uuid4

from app.infrastructure import question_bus as bus


class QuestionBusTest(IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        self.redis = MagicMock()
        self.redis.get = AsyncMock(return_value=None)
        self.redis.set = AsyncMock(return_value=True)
        self.tx = self.redis.pipeline.return_value.__aenter__.return_value = MagicMock()
        self.tx.execute = AsyncMock()
        self.fields = {"id": str(uuid4()), "expires": str(int(time.time()) + 120), "payload": "{}"}

    async def test_duplicate_is_acknowledged_without_running_graph(self):
        self.redis.get.return_value = "done"
        with patch.object(bus, "run_question_graph") as graph:
            await bus.process(self.redis, "1-0", self.fields)
            graph.assert_not_awaited()
        self.tx.xack.assert_called_once_with(bus.COMMANDS, bus.GROUP, "1-0")
        self.tx.xadd.assert_not_called()
        self.tx.execute.assert_awaited_once()

    async def test_invalid_request_returns_failure(self):
        await bus.process(self.redis, "1-0", self.fields)
        event = self.tx.xadd.call_args.args[1]
        self.assertEqual(event["event"], "questions.failed")
        self.assertEqual(event["id"], self.fields["id"])
        self.assertEqual(json.loads(event["payload"]), {})
        self.tx.execute.assert_awaited_once()

    async def test_reclaimed_command_does_not_repeat_provider_call(self):
        self.redis.set.return_value = False
        self.redis.get.return_value = "1-0"
        with patch.object(bus, "run_question_graph") as graph:
            await bus.process(self.redis, "1-0", self.fields)
            graph.assert_not_awaited()
        self.assertEqual(self.tx.xadd.call_args.args[1]["event"], "questions.failed")
