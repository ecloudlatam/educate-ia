import re
from typing import Any

from fastapi import APIRouter, Depends, HTTPException

from app.application.ports import read_thread
from app import wiring
from app.core.auth import authenticate
from app.core.config import get_langsmith_settings
from app.domain.questions import QuestionGraphRequest
from app.graphs.questions.graph import get_runtime_graph, graph
from app.infrastructure.checkpointer import get_checkpointer_backend

router = APIRouter(prefix="/graph", dependencies=[Depends(authenticate)])


@router.get("/topology")
async def graph_topology() -> dict[str, Any]:
    drawable = graph.get_graph()
    return {
        "graph_id": "educa_question_graph",
        "nodes": list(drawable.nodes.keys()),
        "mermaid": drawable.draw_mermaid(),
        "checkpointer": get_checkpointer_backend(),
        **get_langsmith_settings(),
    }


@router.get("/threads/{thread_id}")
async def get_thread_state(thread_id: str) -> dict[str, Any]:
    if not re.fullmatch(r"[\w-]{1,128}", thread_id, re.ASCII):
        raise HTTPException(422, "thread_id inválido")

    snapshot = await read_thread(get_runtime_graph(), thread_id)
    values = snapshot.values if snapshot and getattr(snapshot, "values", None) else {}
    if not values:
        raise HTTPException(404, "Hilo no encontrado")

    items = values.get("compiled_items") or values.get("working_items") or values.get("items") or []
    return {
        "thread_id": thread_id,
        "next": list(snapshot.next or ()),
        "revision_rounds": int(values.get("revision_round") or 0),
        "quality_report": values.get("quality_report"),
        "items_count": len(items),
        "total_tokens": int(values.get("total_tokens") or 0),
        "traces": values.get("traces") or [],
    }


@router.post("/questions")
async def run_question_graph(payload: QuestionGraphRequest) -> dict[str, Any]:
    return await wiring.run_question_graph(payload)
