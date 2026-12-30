import uuid
from contextlib import nullcontext
from typing import Any, Callable

from app.application.ports import Graph
from app.domain.study_plan import (
    StudyPlanGraphState,
    StudyPlanOverviewRequest,
    StudyPlanTurnRequest,
)


async def run_study_plan_overview(payload: StudyPlanOverviewRequest, *, runtime: Callable[[], Graph], default_model: Callable[[], str], settings: Callable[[], dict]) -> dict[str, Any]:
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
        "model_name": payload.model_name or default_model(),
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

    final_state = await runtime().ainvoke(initial_state, config=run_config)
    return {
        "thread_id": thread_id,
        "langsmith_run_id": run_id_str,
        **settings(),
        "stage": final_state.get("stage", "awaiting_scope"),
        "book_summary": final_state.get("book_summary", ""),
        "assistant_message": final_state.get("assistant_message", ""),
        "traces": final_state.get("traces") or [],
        "consumption_logs": final_state.get("consumption_logs") or [],
        "total_tokens": int(final_state.get("total_tokens") or 0),
    }



async def run_study_plan_turn(payload: StudyPlanTurnRequest, *, runtime: Callable[[], Graph], default_model: Callable[[], str], settings: Callable[[], dict], visuals: Callable = nullcontext) -> dict[str, Any]:
    run_uuid = uuid.uuid4()
    run_id_str = str(run_uuid)
    thread_id = payload.thread_id or f"study-plan-{run_id_str}"

    initial_state: StudyPlanGraphState = {
        "mode": "turn",
        "retrieval": payload.retrieval,
        "review_passed": False,
        "retry_keywords": "",
        "assistant_message": "",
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
        "model_name": payload.model_name or default_model(),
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

    async with visuals(payload) as notice:
        final_state = await runtime().ainvoke(initial_state, config=run_config)
    reply = final_state.get("assistant_message") or ""
    if notice and final_state.get("action") != "fetch_scope":
        reply = f"{notice}\n\n{reply}".strip()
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
        **settings(),
        "action": final_state.get("action", "reply"),
        "intent": final_state.get("intent"),
        "gate_decision": final_state.get("gate_decision"),
        "intent_confidence": final_state.get("intent_confidence"),
        "stage": final_state.get("stage", payload.stage),
        "page_start": final_state.get("page_start"),
        "page_end": final_state.get("page_end"),
        "section_ids": final_state.get("section_ids") or [],
        "scope_summary": final_state.get("scope_summary") or payload.scope_summary,
        "assistant_message": reply,
        "review_passed": final_state.get("review_passed", False),
        "retry_keywords": final_state.get("retry_keywords", ""),
        "plan_json": final_state.get("plan_json"),
        "plan_updated": bool(final_state.get("plan_updated")),
        "generated_document": final_state.get("generated_document"),
        "document_updated": bool(final_state.get("document_updated")),
        "traces": turn_traces,
        "consumption_logs": turn_logs,
        "total_tokens": turn_tokens,
    }
