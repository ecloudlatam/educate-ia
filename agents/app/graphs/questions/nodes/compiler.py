from __future__ import annotations

import re
import time
from typing import Any

from langchain_core.messages import HumanMessage, SystemMessage

from app.core.config import get_default_gemini_model
from app.domain.questions import (
    QUESTION_TYPE_LABELS,
    GeneratedScenario,
    QuestionGraphState,
)
from app.graphs.questions.prompts import SCENARIO_SYSTEM_PROMPT
from app.graphs.questions.sanitizer import clean_and_sample_excerpt, single_line
from app.infrastructure import llm as llm_infra


async def join_questions(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo de sincronización (Fan-In) tras ejecutar los nodos paralelos de preguntas."""
    return {
        "working_items": list(state.get("items") or []),
        "revision_round": 0,
        "flagged_issues": [],
    }


def route_after_questions(state: QuestionGraphState) -> str:
    if state.get("create_scenario"):
        return "node_scenario"
    return "compile_material"


async def node_scenario(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo generador de Escenario académico para la Biblioteca y Evaluaciones."""
    model_name = state.get("model_name") or get_default_gemini_model()
    source_title = state.get("source_title") or "Documento académico"
    sections = state.get("section_titles") or []
    topics = ", ".join(sections[:8]) if sections else f"Páginas {state.get('page_start', 1)}–{state.get('page_end', 1)}"
    excerpt, _ = clean_and_sample_excerpt(state.get("context_excerpt") or "", 16000)
    plan = state.get("exam_plan") if isinstance(state.get("exam_plan"), dict) else {}
    plan_summary = single_line(str(plan.get("content_summary") or ""), 600)
    plan_objectives = "; ".join(
        str(o).strip() for o in (plan.get("learning_objectives") or [])[:4] if str(o).strip()
    )
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    system_text = SCENARIO_SYSTEM_PROMPT
    prompt_text = (
        f'Diseña un escenario práctico de evaluación basado en "{source_title}" ({topics}).\n'
        + (f"Núcleo temático del examen: {plan_summary}\n" if plan_summary else "")
        + (f"Objetivos de aprendizaje: {plan_objectives}\n" if plan_objectives else "")
        + "Reglas:\n"
        "1. Plantea una situación realista de la asignatura (rol del estudiante, contexto y problema a resolver). "
        "PROHIBIDO hablar de la editorial, portafolios comerciales, índices o estructura del libro.\n"
        "2. Devuelve `body` (situación realista, rol del estudiante y caso a resolver, máx. 1 200 caracteres) "
        "y `goal` (objetivo observable al finalizar, máx. 350 caracteres).\n\n"
        f"CONTENIDO DE REFERENCIA:\n{excerpt}"
    )

    started = time.perf_counter()
    try:
        llm = llm_infra.build_llm(model_name)
        structured = llm.with_structured_output(GeneratedScenario, include_raw=True)
        result = await llm_infra.invoke(
            structured,
            [SystemMessage(content=system_text), HumanMessage(content=prompt_text)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: GeneratedScenario | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(raw_msg)
        scenario_dict = parsed.model_dump() if parsed else None
    except Exception as exc:
        duration_ms = int((time.perf_counter() - started) * 1000)
        return {
            "scenario": None,
            "traces": [
                {
                    "node": "scenario",
                    "label": "Escenario de evaluación",
                    "status": "failed",
                    "tokens": 0,
                    "error": str(exc),
                    "langsmith_run_id": run_id,
                }
            ],
            "consumption_logs": [
                {
                    "provider": "gemini",
                    "model": model_name,
                    "extracted_type": "LangGraph · Escenario de evaluación",
                    "request_payload": {
                        "langsmith_run_id": run_id,
                        "node": "node_scenario",
                        "prompt": prompt_text,
                    },
                    "response_payload": {"error": str(exc), "langsmith_run_id": run_id},
                    "prompt_tokens": 0,
                    "completion_tokens": 0,
                    "total_tokens": 0,
                    "duration_ms": duration_ms,
                    "status": "failed",
                }
            ],
        }

    return {
        "scenario": scenario_dict,
        "traces": [
            {
                "node": "scenario",
                "label": "Escenario de evaluación",
                "status": "succeeded",
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            {
                "provider": "gemini",
                "model": model_name,
                "extracted_type": "LangGraph · Escenario de evaluación",
                "request_payload": {
                    "langsmith_run_id": run_id,
                    "node": "node_scenario",
                    "prompt": prompt_text,
                },
                "response_payload": {
                    "langsmith_run_id": run_id,
                    "scenario": scenario_dict,
                    "tokens": {
                        "prompt": prompt_tok,
                        "completion": comp_tok,
                        "total": total_tok,
                    },
                },
                "prompt_tokens": prompt_tok,
                "completion_tokens": comp_tok,
                "total_tokens": total_tok,
                "duration_ms": duration_ms,
                "status": "succeeded",
            }
        ],
    }


async def compile_material(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo final: deduplica, ordena las preguntas por tipo (máx. 30) y suma tokens totales."""
    order = list(QUESTION_TYPE_LABELS.keys())
    raw_items = list(state.get("working_items") or state.get("items") or [])
    raw_items.sort(key=lambda item: order.index(item.get("type")) if item.get("type") in order else 99)

    deduped: list[dict[str, Any]] = []
    seen_stems: set[str] = set()
    for item in raw_items:
        stem_key = re.sub(
            r"[^a-z0-9áéíóúñ]+", " ", str(item.get("compiled_question") or "").lower()
        ).strip()[:110]
        if stem_key and stem_key in seen_stems:
            continue
        if stem_key:
            seen_stems.add(stem_key)
        deduped.append(item)

    capped = deduped[:30]

    questions = [single_line(item.get("compiled_question", ""), 490) for item in capped]
    answers = [single_line(item.get("compiled_answer", "-"), 900) or "-" for item in capped]
    logs = list(state.get("consumption_logs") or [])
    total_tokens = sum(int(entry.get("total_tokens") or 0) for entry in logs)

    return {
        "compiled_items": capped,
        "compiled_body": "\n".join(questions),
        "compiled_expected": "\n".join(answers),
        "total_tokens": total_tokens,
    }
