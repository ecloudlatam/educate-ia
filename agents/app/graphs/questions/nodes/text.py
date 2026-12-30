from __future__ import annotations

import time
from typing import Any

from langchain_core.messages import HumanMessage, SystemMessage

from app.core.config import get_default_gemini_model
from app.domain.questions import (
    NODE_NAMES,
    QUESTION_TYPE_LABELS,
    GeneratedTextBatch,
    QuestionGraphState,
)
from app.graphs.questions.prompts import (
    TEXT_NODE_SYSTEM_PROMPT,
    format_plan_directive,
    type_instructions,
)
from app.graphs.questions.sanitizer import single_line
from app.infrastructure import llm as llm_infra


async def _run_text_node(state: QuestionGraphState, qtype: str) -> dict[str, Any]:
    label = QUESTION_TYPE_LABELS[qtype]
    by_type = state.get("questions_by_type") or {}
    count = max(1, int(by_type.get(qtype) or state.get("questions_per_type") or 2))
    model_name = state.get("model_name") or get_default_gemini_model()
    source_title = state.get("source_title") or "Documento académico"
    page_start = int(state.get("page_start") or 1)
    page_end = int(state.get("page_end") or page_start)
    excerpt = state.get("context_excerpt") or ""
    plan_block = format_plan_directive(state, qtype)
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    system_text = TEXT_NODE_SYSTEM_PROMPT
    user_prompt = (
        f'Actúas como el nodo especializado "{label}".\n'
        f"Documento fuente: {source_title} (páginas {page_start} a {page_end}).\n\n"
        + (f"{plan_block}\n\n" if plan_block else "")
        + f"Instrucción del nodo:\n{type_instructions(qtype, count)}\n"
        f"Cantidad exacta solicitada: {count}.\n"
        "Reglas estrictas de calidad pedagógica:\n"
        "1. Usa ÚNICAMENTE contenido académico real presente en el fragmento recuperado debajo.\n"
        "2. PROHIBIDO contenido editorial o meta-libro: nunca preguntes sobre editoriales, plataformas/portafolios comerciales "
        "(ej. Portafolio Mentor, Maya Ediciones), portada, derechos de autor, índice ni nombres de secciones del libro "
        "('Apertura de unidad', 'Evaluación diagnóstica', 'Página de entrada de bloque', 'Conoce tu libro').\n"
        "3. PREGUNTAS AUTOCONTENIDAS: cada pregunta debe plantear claramente el tema, concepto o situación que evalúa para entenderse sola; "
        "jamás preguntes '¿qué dice la página X?' ni 'según el bloque...' sin explicar de qué contenido se trata.\n"
        "4. CERO REPETICIÓN: respeta estrictamente tus subtemas asignados y no repitas conceptos reservados para otros nodos.\n"
        "5. `compiled_question` debe ir en UNA SOLA LÍNEA de máximo 440 caracteres.\n"
        "6. `compiled_answer` debe ir en UNA SOLA LÍNEA con la respuesta correcta, justificación breve y página (pág. N).\n\n"
        f"FRAGMENTOS RECUPERADOS POR PAGEINDEX:\n{excerpt}"
    )

    started = time.perf_counter()
    try:
        llm = llm_infra.build_llm(model_name)
        structured = llm.with_structured_output(GeneratedTextBatch, include_raw=True)
        result = await llm_infra.invoke(
            structured,
            [SystemMessage(content=system_text), HumanMessage(content=user_prompt)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: GeneratedTextBatch | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(raw_msg)
        raw_items = [item.model_dump() for item in (parsed.items if parsed else [])]
    except Exception as exc:
        duration_ms = int((time.perf_counter() - started) * 1000)
        return {
            "traces": [
                {
                    "node": qtype,
                    "label": label,
                    "status": "failed",
                    "count": 0,
                    "tokens": 0,
                    "error": str(exc),
                    "langsmith_run_id": run_id,
                }
            ],
            "consumption_logs": [
                {
                    "provider": "gemini",
                    "model": model_name,
                    "extracted_type": f"LangGraph · {label}",
                    "request_payload": {
                        "langsmith_run_id": run_id,
                        "node": NODE_NAMES[qtype],
                        "system": system_text,
                        "prompt": user_prompt,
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

    built_items: list[dict[str, Any]] = []
    for entry in raw_items[:count]:
        q_line = single_line(entry.get("compiled_question", ""), 480)
        a_line = single_line(entry.get("compiled_answer", "-"), 850) or "-"
        if not q_line:
            continue
        built_items.append(
            {
                "type": qtype,
                "type_label": label,
                "topic": entry.get("topic", ""),
                "page_ref": int(entry.get("page_ref") or page_start),
                "compiled_question": q_line,
                "compiled_answer": a_line,
                "options": entry.get("options") or [],
                "image_options": [],
            }
        )

    return {
        "items": built_items,
        "traces": [
            {
                "node": qtype,
                "label": label,
                "status": "succeeded",
                "count": len(built_items),
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            {
                "provider": "gemini",
                "model": model_name,
                "extracted_type": f"LangGraph · {label}",
                "request_payload": {
                    "langsmith_run_id": run_id,
                    "node": NODE_NAMES[qtype],
                    "system": system_text,
                    "prompt": user_prompt,
                },
                "response_payload": {
                    "langsmith_run_id": run_id,
                    "items": raw_items,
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


async def node_multiple_choice(state: QuestionGraphState) -> dict[str, Any]:
    return await _run_text_node(state, "multiple_choice")


async def node_open_ended(state: QuestionGraphState) -> dict[str, Any]:
    return await _run_text_node(state, "open_ended")


async def node_true_false(state: QuestionGraphState) -> dict[str, Any]:
    return await _run_text_node(state, "true_false")


async def node_fill_blank(state: QuestionGraphState) -> dict[str, Any]:
    return await _run_text_node(state, "fill_blank")


async def node_matching(state: QuestionGraphState) -> dict[str, Any]:
    return await _run_text_node(state, "matching")


async def node_sequence(state: QuestionGraphState) -> dict[str, Any]:
    return await _run_text_node(state, "sequence")
