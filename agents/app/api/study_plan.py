import re
from typing import Any
import uuid

from fastapi import APIRouter, Depends, HTTPException

from app.core.auth import authenticate
from app.core.config import get_default_gemini_model, get_langsmith_settings
from app.domain.study_plan import (
    StudyPlanGraphState,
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

    snapshot = await get_runtime_graph().aget_state({"configurable": {"thread_id": thread_id}})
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
    run_uuid = uuid.uuid4()
    run_id_str = str(run_uuid)
    thread_id = payload.thread_id or f"study-plan-{run_id_str}"

    initial_state: StudyPlanGraphState = {
        "mode": "overview",
        "material_id": payload.material_id,
        "book_title": payload.book_title,
        "methodology": payload.methodology,
        "stage": "awaiting_scope",
        "page_count": payload.page_count,
        "sections": [sec.model_dump() for sec in payload.sections],
        "sample_excerpt": payload.sample_excerpt,
        "model_name": payload.model_name or get_default_gemini_model(),
        "thread_id": thread_id,
        "langsmith_run_id": run_id_str,
        "traces": [],
        "consumption_logs": [],
        "total_tokens": 0,
    }

    run_config = {
        "run_id": run_uuid,
        "run_name": f"EducaIA · Resumen Libro · {payload.book_title}",
        "tags": ["educate-ia", "study-plan", payload.methodology],
        "configurable": {"thread_id": thread_id},
    }

    final_state = await get_runtime_graph().ainvoke(initial_state, config=run_config)
    return {
        "thread_id": thread_id,
        "langsmith_run_id": run_id_str,
        **get_langsmith_settings(),
        "stage": final_state.get("stage", "awaiting_scope"),
        "book_summary": final_state.get("book_summary", ""),
        "assistant_message": final_state.get("assistant_message", ""),
        "traces": final_state.get("traces") or [],
        "consumption_logs": final_state.get("consumption_logs") or [],
        "total_tokens": int(final_state.get("total_tokens") or 0),
    }


@router.post("/turn")
async def run_study_plan_turn(payload: StudyPlanTurnRequest) -> dict[str, Any]:
    run_uuid = uuid.uuid4()
    run_id_str = str(run_uuid)
    thread_id = payload.thread_id or f"study-plan-{run_id_str}"

    initial_state: StudyPlanGraphState = {
        "mode": "turn",
        "material_id": payload.material_id,
        "book_title": payload.book_title,
        "methodology": payload.methodology,
        "stage": payload.stage,
        "page_count": payload.page_count,
        "sections": [sec.model_dump() for sec in payload.sections],
        "page_start": payload.page_start,
        "page_end": payload.page_end,
        "section_ids": payload.section_ids,
        "book_summary": payload.book_summary,
        "scope_summary": payload.scope_summary,
        "slice_excerpt": payload.slice_excerpt,
        "current_plan": payload.current_plan,
        "available_images": [img.model_dump() for img in payload.available_images],
        "history": [turn.model_dump() for turn in payload.history],
        "user_message": payload.user_message,
        "resolved_scope": payload.resolved_scope,
        "model_name": payload.model_name or get_default_gemini_model(),
        "thread_id": thread_id,
        "langsmith_run_id": run_id_str,
        "action": "reply",
        "plan_updated": False,
        "document_updated": False,
        "generated_document": None,
        "traces": [],
        "consumption_logs": [],
        "total_tokens": 0,
    }

    run_config = {
        "run_id": run_uuid,
        "run_name": f"EducaIA · Plan Estudio ({payload.stage}) · {payload.book_title}",
        "tags": ["educate-ia", "study-plan", payload.methodology, payload.stage],
        "configurable": {"thread_id": thread_id},
    }

    final_state = await get_runtime_graph().ainvoke(initial_state, config=run_config)
    turn_traces = [
        t for t in (final_state.get("traces") or []) if t.get("langsmith_run_id") == run_id_str
    ]
    turn_logs = [
        log
        for log in (final_state.get("consumption_logs") or [])
        if (log.get("request_payload") or {}).get("langsmith_run_id") == run_id_str
    ]
    turn_tokens = sum(int(log.get("total_tokens") or 0) for log in turn_logs)
    return {
        "thread_id": thread_id,
        "langsmith_run_id": run_id_str,
        **get_langsmith_settings(),
        "action": final_state.get("action", "reply"),
        "intent": final_state.get("intent"),
        "gate_decision": final_state.get("gate_decision"),
        "intent_confidence": final_state.get("intent_confidence"),
        "stage": final_state.get("stage", payload.stage),
        "page_start": final_state.get("page_start"),
        "page_end": final_state.get("page_end"),
        "section_ids": final_state.get("section_ids") or [],
        "scope_summary": final_state.get("scope_summary") or payload.scope_summary,
        "assistant_message": final_state.get("assistant_message") or "",
        "plan_json": final_state.get("plan_json"),
        "plan_updated": bool(final_state.get("plan_updated")),
        "generated_document": final_state.get("generated_document"),
        "document_updated": bool(final_state.get("document_updated")),
        "traces": turn_traces,
        "consumption_logs": turn_logs,
        "total_tokens": turn_tokens,
    }
