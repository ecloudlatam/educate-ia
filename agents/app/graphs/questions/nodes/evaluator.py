from __future__ import annotations

import json
import time
from typing import Any

from langchain_core.messages import HumanMessage, SystemMessage

from app.core.config import get_default_gemini_model
from app.domain.questions import (
    QualityEvaluation,
    QuestionGraphState,
    RefinedQuestionBatch,
)
from app.graphs.questions.prompts import (
    EVALUATOR_SYSTEM_PROMPT,
    REFINER_SYSTEM_PROMPT,
)
from app.graphs.questions.sanitizer import clean_and_sample_excerpt, single_line
from app.infrastructure import llm as llm_infra


async def evaluate_quality(state: QuestionGraphState) -> dict[str, Any]:
    """Subagente Quality Evaluator: audita las preguntas generadas y detecta defectos reales."""
    items = list(state.get("working_items") or state.get("items") or [])
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")
    revision_round = int(state.get("revision_round") or 0)

    if not items or state.get("enable_quality_loop") is False:
        return {
            "working_items": items,
            "flagged_issues": [],
            "quality_report": {
                "approved": True,
                "overall_score": 100,
                "summary": "Evaluación omitida.",
                "issues": [],
                "revision_round": revision_round,
            },
            "traces": [
                {
                    "node": "evaluate_quality",
                    "label": "Quality Evaluator (Revisión pedagógica)",
                    "status": "skipped",
                    "round": revision_round,
                    "tokens": 0,
                    "langsmith_run_id": run_id,
                }
            ],
        }

    model_name = state.get("model_name") or get_default_gemini_model()
    excerpt, _ = clean_and_sample_excerpt(state.get("context_excerpt") or "", 18000)

    review_catalog = [
        {
            "item_index": idx,
            "type": item.get("type"),
            "topic": item.get("topic"),
            "page_ref": item.get("page_ref"),
            "question": item.get("compiled_question"),
            "answer": item.get("compiled_answer"),
            "has_images": bool(item.get("image_options")),
        }
        for idx, item in enumerate(items)
    ]

    user_prompt = (
        f"Ronda de evaluación: {revision_round + 1}.\n"
        f"Total de preguntas a revisar: {len(review_catalog)}.\n\n"
        "Criterios estrictos de rechazo (marca SOLO los `item_index` con fallos reales):\n"
        "1. Menciona editoriales, portadas, créditos, índices o estructura del libro.\n"
        "2. No es autocontenida (ej. pregunta '¿qué dice la página X?' sin contexto).\n"
        "3. Duplica el mismo concepto o respuesta que otro ítem de la lista.\n"
        "4. La respuesta no coincide con el enunciado o contradice el texto académico.\n"
        "Nota: evita rechazar ítems con `has_images=true` salvo error grave de redacción.\n\n"
        f"PREGUNTAS A AUDITAR (JSON):\n{json.dumps(review_catalog, ensure_ascii=False)}\n\n"
        f"TEXTO DE REFERENCIA:\n{excerpt}"
    )

    started = time.perf_counter()
    try:
        llm = llm_infra.build_llm(model_name)
        structured = llm.with_structured_output(QualityEvaluation, include_raw=True)
        result = await llm_infra.invoke(
            structured,
            [SystemMessage(content=EVALUATOR_SYSTEM_PROMPT), HumanMessage(content=user_prompt)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: QualityEvaluation | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(raw_msg)
    except Exception as exc:
        duration_ms = int((time.perf_counter() - started) * 1000)
        return {
            "working_items": items,
            "flagged_issues": [],
            "quality_report": {
                "approved": True,
                "overall_score": 0,
                "summary": f"Evaluador omitido por error: {exc}",
                "issues": [],
                "revision_round": revision_round,
            },
            "traces": [
                {
                    "node": "evaluate_quality",
                    "label": "Quality Evaluator (Revisión pedagógica)",
                    "status": "failed",
                    "round": revision_round,
                    "tokens": 0,
                    "error": str(exc),
                    "langsmith_run_id": run_id,
                }
            ],
            "consumption_logs": [
                {
                    "provider": "gemini",
                    "model": model_name,
                    "extracted_type": "LangGraph · Quality Evaluator",
                    "request_payload": {
                        "langsmith_run_id": run_id,
                        "node": "evaluate_quality",
                        "round": revision_round,
                        "items_count": len(items),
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

    valid_issues: list[dict[str, Any]] = []
    if parsed and not parsed.approved:
        seen_idx: set[int] = set()
        for issue in parsed.issues:
            if 0 <= issue.item_index < len(items) and issue.item_index not in seen_idx:
                # Never overwrite visual image_options slot structures unless text-only
                if items[issue.item_index].get("image_options"):
                    continue
                seen_idx.add(issue.item_index)
                valid_issues.append(issue.model_dump())

    approved = (parsed.approved if parsed else True) or not valid_issues
    report = {
        "approved": approved,
        "overall_score": int(parsed.overall_score) if parsed else 100,
        "summary": parsed.summary if parsed else "",
        "issues": valid_issues,
        "revision_round": revision_round,
    }

    return {
        "working_items": items,
        "flagged_issues": valid_issues,
        "quality_report": report,
        "traces": [
            {
                "node": "evaluate_quality",
                "label": "Quality Evaluator (Revisión pedagógica)",
                "status": "approved" if approved else "rework_required",
                "round": revision_round,
                "score": report["overall_score"],
                "issues_found": len(valid_issues),
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            {
                "provider": "gemini",
                "model": model_name,
                "extracted_type": "LangGraph · Quality Evaluator",
                "request_payload": {
                    "langsmith_run_id": run_id,
                    "node": "evaluate_quality",
                    "round": revision_round,
                    "items_count": len(items),
                },
                "response_payload": {
                    "langsmith_run_id": run_id,
                    "quality_report": report,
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


def route_after_evaluation(state: QuestionGraphState) -> str:
    """Enrutador del bucle iterativo: refina si hay hallazgos y quedan vueltas, o sigue al cierre."""
    flagged = state.get("flagged_issues") or []
    revision_round = int(state.get("revision_round") or 0)
    max_revisions = int(state.get("max_revisions", 1))

    if flagged and revision_round < max_revisions:
        return "refine_questions"
    if state.get("create_scenario"):
        return "node_scenario"
    return "compile_material"


async def refine_questions(state: QuestionGraphState) -> dict[str, Any]:
    """Subagente Refiner (Prompt Enhancer): corrige únicamente las preguntas observadas por el auditor."""
    items = [dict(item) for item in (state.get("working_items") or state.get("items") or [])]
    issues = list(state.get("flagged_issues") or [])
    revision_round = int(state.get("revision_round") or 0)
    next_round = revision_round + 1
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    if not items or not issues:
        return {
            "working_items": items,
            "flagged_issues": [],
            "revision_round": next_round,
        }

    model_name = state.get("model_name") or get_default_gemini_model()
    excerpt, _ = clean_and_sample_excerpt(state.get("context_excerpt") or "", 18000)

    to_fix = []
    for issue in issues:
        idx = int(issue.get("item_index", -1))
        if 0 <= idx < len(items):
            target = items[idx]
            to_fix.append(
                {
                    "item_index": idx,
                    "type": target.get("type"),
                    "type_label": target.get("type_label"),
                    "current_question": target.get("compiled_question"),
                    "current_answer": target.get("compiled_answer"),
                    "issue_reason": issue.get("reason"),
                    "fix_instruction": issue.get("fix_instruction"),
                }
            )

    user_prompt = (
        f"Ronda de refinamiento #{next_round}.\n"
        "Corrige ÚNICAMENTE los ítems listados abajo respetando su `item_index` y su `type` original.\n"
        "Reglas:\n"
        "1. `compiled_question` en UNA SOLA LÍNEA (máx. 440 caracteres), autocontenida y sin contenido editorial.\n"
        "2. `compiled_answer` en UNA SOLA LÍNEA con respuesta correcta, justificación breve y página.\n\n"
        f"ÍTEMS A CORREGIR:\n{json.dumps(to_fix, ensure_ascii=False)}\n\n"
        f"TEXTO ACADÉMICO DE REFERENCIA:\n{excerpt}"
    )

    started = time.perf_counter()
    try:
        llm = llm_infra.build_llm(model_name)
        structured = llm.with_structured_output(RefinedQuestionBatch, include_raw=True)
        result = await llm_infra.invoke(
            structured,
            [SystemMessage(content=REFINER_SYSTEM_PROMPT), HumanMessage(content=user_prompt)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: RefinedQuestionBatch | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(raw_msg)
    except Exception as exc:
        duration_ms = int((time.perf_counter() - started) * 1000)
        return {
            "working_items": items,
            "flagged_issues": [],
            "revision_round": next_round,
            "traces": [
                {
                    "node": "refine_questions",
                    "label": "Prompt Enhancer / Refiner",
                    "status": "failed",
                    "round": next_round,
                    "tokens": 0,
                    "error": str(exc),
                    "langsmith_run_id": run_id,
                }
            ],
            "consumption_logs": [
                {
                    "provider": "gemini",
                    "model": model_name,
                    "extracted_type": "LangGraph · Refiner",
                    "request_payload": {
                        "langsmith_run_id": run_id,
                        "node": "refine_questions",
                        "round": next_round,
                        "flagged_count": len(to_fix),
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

    patched_count = 0
    for refined in (parsed.items if parsed else []):
        idx = refined.item_index
        if 0 <= idx < len(items):
            q_line = single_line(refined.compiled_question, 480)
            a_line = single_line(refined.compiled_answer, 850) or "-"
            if q_line:
                items[idx]["compiled_question"] = q_line
                items[idx]["compiled_answer"] = a_line
                if refined.options:
                    items[idx]["options"] = refined.options
                patched_count += 1

    return {
        "working_items": items,
        "flagged_issues": [],
        "revision_round": next_round,
        "traces": [
            {
                "node": "refine_questions",
                "label": "Prompt Enhancer / Refiner",
                "status": "succeeded",
                "round": next_round,
                "patched": patched_count,
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            {
                "provider": "gemini",
                "model": model_name,
                "extracted_type": "LangGraph · Refiner",
                "request_payload": {
                    "langsmith_run_id": run_id,
                    "node": "refine_questions",
                    "round": next_round,
                    "flagged_count": len(to_fix),
                },
                "response_payload": {
                    "langsmith_run_id": run_id,
                    "patched": patched_count,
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
