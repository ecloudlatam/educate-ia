import re
from typing import Any

from fastapi import APIRouter, Depends, HTTPException

from app.application.ports import read_thread
from app import wiring
from app.core.auth import authenticate
from app.core.config import get_langsmith_settings
from app.domain.study_plan import (
    StudyPlanOverviewRequest,
    StudyPlanTurnRequest,
)
from app.graphs.study_plan.graph import get_runtime_graph, graph
from app.infrastructure.checkpointer import get_checkpointer_backend

router = APIRouter(prefix="/graph/study-plan", dependencies=[Depends(authenticate)])


@router.get("/topology")
async def study_plan_topology() -> dict[str, Any]:
    drawable = graph.get_graph()
    return {
        "graph_id": "educa_study_plan_graph",
        "nodes": list(drawable.nodes.keys()),
        "mermaid": drawable.draw_mermaid(),
        "checkpointer": get_checkpointer_backend(),
        **get_langsmith_settings(),
    }


@router.get("/threads/{thread_id}")
async def get_study_plan_thread_state(thread_id: str) -> dict[str, Any]:
    if not re.fullmatch(r"[\w-]{1,128}", thread_id, re.ASCII):
        raise HTTPException(422, "thread_id inválido")

    snapshot = await read_thread(get_runtime_graph(), thread_id)
    values = snapshot.values if snapshot and getattr(snapshot, "values", None) else {}
    if not values:
        raise HTTPException(404, "Hilo no encontrado")

    return {
        "thread_id": thread_id,
        "checkpointer": get_checkpointer_backend(),
        "stage": values.get("stage"),
        "book_title": values.get("book_title"),
        "methodology": values.get("methodology"),
        "page_start": values.get("page_start"),
        "page_end": values.get("page_end"),
        "has_plan": bool(values.get("current_plan") or values.get("plan_json")),
        "total_tokens": int(values.get("total_tokens") or 0),
    }


@router.post("/overview")
async def run_study_plan_overview(payload: StudyPlanOverviewRequest) -> dict[str, Any]:
    return await wiring.run_study_plan_overview(payload)


@router.post("/turn")
async def run_study_plan_turn(payload: StudyPlanTurnRequest) -> dict[str, Any]:
    return await wiring.run_study_plan_turn(payload)
