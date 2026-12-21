import re
from typing import Any
import uuid

from fastapi import APIRouter, Depends, HTTPException

from app.core.auth import authenticate
from app.core.config import get_default_gemini_model, get_langsmith_settings
from app.domain.questions import QuestionGraphRequest, QuestionGraphState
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

    snapshot = await get_runtime_graph().aget_state({"configurable": {"thread_id": thread_id}})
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
    run_uuid = uuid.uuid4()
    run_id_str = str(run_uuid)
    thread_id = payload.thread_id or f"questions-{run_id_str}"

    initial_state: QuestionGraphState = {
        "source_material_id": payload.source_material_id,
        "source_title": payload.source_title,
        "institution_id": payload.institution_id,
        "group_id": payload.group_id,
        "user_id": payload.user_id,
        "page_start": payload.page_start,
        "page_end": payload.page_end,
        "section_titles": payload.section_titles,
        "context_excerpt": payload.context_excerpt,
        "images": [img.model_dump() for img in payload.images],
        "question_types": payload.question_types,
        "questions_per_type": payload.questions_per_type,
        "questions_by_type": payload.questions_by_type,
        "create_scenario": payload.create_scenario,
        "model_name": payload.model_name or get_default_gemini_model(),
        "thread_id": thread_id,
        "enable_quality_loop": payload.enable_quality_loop,
        "max_revisions": payload.max_revisions,
        "revision_round": 0,
        "langsmith_run_id": run_id_str,
        "items": [],
        "working_items": [],
        "flagged_issues": [],
        "traces": [],
        "consumption_logs": [],
    }

    run_config = {
        "run_id": run_uuid,
        "run_name": f"EducaIA · {payload.source_title} (págs. {payload.page_start}-{payload.page_end})",
        "tags": ["educate-ia", "question-graph", *payload.question_types],
        "configurable": {"thread_id": thread_id},
        "metadata": {
            "thread_id": thread_id,
            "institution_id": payload.institution_id,
            "group_id": payload.group_id,
            "user_id": payload.user_id,
            "source_material_id": payload.source_material_id,
            "page_range": f"{payload.page_start}-{payload.page_end}",
        },
    }

    final_state = await get_runtime_graph().ainvoke(initial_state, config=run_config)
    return {
        "thread_id": thread_id,
        "langsmith_run_id": run_id_str,
        **get_langsmith_settings(),
        "items": final_state.get("compiled_items") or final_state.get("items") or [],
        "exam_plan": final_state.get("exam_plan"),
        "quality_report": final_state.get("quality_report"),
        "revision_rounds": int(final_state.get("revision_round") or 0),
        "scenario": final_state.get("scenario"),
        "compiled_body": final_state.get("compiled_body") or "",
        "compiled_expected": final_state.get("compiled_expected") or "",
        "traces": final_state.get("traces") or [],
        "consumption_logs": final_state.get("consumption_logs") or [],
        "total_tokens": int(final_state.get("total_tokens") or 0),
    }
