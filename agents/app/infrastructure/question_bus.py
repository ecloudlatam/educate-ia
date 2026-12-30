"""Durable, single-consumer-group agent processing over Redis Streams."""
import asyncio
import json
import logging
import os
import time
from contextlib import asynccontextmanager
from uuid import UUID, uuid4

from pydantic_core import to_jsonable_python
from redis.asyncio import Redis
from redis.exceptions import ResponseError

from app.wiring import run_study_plan_overview, run_study_plan_turn
from app.domain.study_plan import StudyPlanOverviewRequest, StudyPlanTurnRequest
from app.wiring import run_question_graph
from app.domain.questions import QuestionGraphRequest

COMMANDS = "educate:questions:v1:commands"
RESULTS = "educate:questions:v1:results"
GROUP = "agents"
STUDY = "educate:study:v1:commands"
STUDY_RESULTS = "educate:study:v1:results"


async def generate(key: str, payload: str, stream: str):
    if stream == STUDY:
        body = json.loads(payload)
        if body["operation"] == "overview":
            return await run_study_plan_overview(StudyPlanOverviewRequest.model_validate(body["request"]))
        if body["operation"] == "turn":
            return await run_study_plan_turn(StudyPlanTurnRequest.model_validate(body["request"]))
        raise ValueError("Invalid study operation")
    request = QuestionGraphRequest.model_validate_json(payload)
    request.thread_id = f"questions-{key}"
    return await run_question_graph(request)


logger = logging.getLogger(__name__)


async def process(redis: Redis, entry: str, fields: dict[str, str], stream: str = COMMANDS) -> None:
    try:
        key = str(UUID(fields["id"]))
        expires = int(fields["expires"])
    except (KeyError, ValueError):
        await acknowledge(redis, entry, stream)
        return

    # Retain a receipt beyond the command lifetime. Never repeat a billable
    # execution after a lost worker: fail the expired lease for manual retry.
    topic = "study" if stream == STUDY else "questions"
    receipt = f"educate:{topic}:v1:receipt:{key}"
    if expires <= time.time() or await redis.get(receipt) == "done":
        await acknowledge(redis, entry, stream)
        return
    owner = await redis.set(receipt, entry, nx=True, ex=7200)
    if owner:
        try:
            async with asyncio.timeout(min(600, expires - time.time())):
                result = await generate(key, fields["payload"], stream)
            data = json.dumps(to_jsonable_python(result), allow_nan=False)
        except Exception as error:
            logger.warning("agent generation failed: %s", type(error).__name__)
            data = "{}"
    elif await redis.get(receipt) == entry:
        # Reclaimed after the original execution deadline.
        data = "{}"
    else:
        await acknowledge(redis, entry, stream)
        return
    async with redis.pipeline(transaction=True) as tx:
        event = "study.completed" if stream == STUDY else "questions.generated"
        tx.xadd(STUDY_RESULTS if stream == STUDY else RESULTS, {
            "id": key, "event": f"{topic}.failed" if data == "{}" else event, "payload": data,
        })
        tx.set(receipt, "done", ex=7200)
        tx.xack(stream, GROUP, entry)
        tx.xdel(stream, entry)
        await tx.execute()


async def acknowledge(redis: Redis, entry: str, stream: str) -> None:
    async with redis.pipeline(transaction=True) as tx:
        tx.xack(stream, GROUP, entry)
        tx.xdel(stream, entry)
        await tx.execute()


async def listen(url: str, stream: str = COMMANDS) -> None:
    consumer = str(uuid4())
    async with Redis.from_url(url, decode_responses=True, socket_timeout=10) as redis:
        while True:
            try:
                try:
                    await redis.xgroup_create(stream, GROUP, id="0", mkstream=True)
                except ResponseError as error:
                    if "BUSYGROUP" not in str(error):
                        raise
                while True:
                    pending = await redis.xautoclaim(stream, GROUP, consumer, 660000, "0-0", count=1)
                    messages = pending[1]
                    if not messages:
                        new = await redis.xreadgroup(GROUP, consumer, {stream: ">"}, count=1, block=3000)
                        messages = new[0][1] if new else []
                    for entry, fields in messages:
                        await process(redis, entry, fields, stream)
            except Exception as error:
                logger.warning("agent bus unavailable: %s", type(error).__name__)
                await asyncio.sleep(5)


@asynccontextmanager
async def question_listener():
    url = os.getenv("QUESTION_BUS_URL")
    if not url:
        yield
        return
    tasks = [asyncio.create_task(listen(url, stream)) for stream in (COMMANDS, STUDY)]
    try:
        yield
    finally:
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
