from __future__ import annotations

import time
from typing import Any

from langchain_core.messages import HumanMessage, SystemMessage

from app.core.config import get_default_gemini_model
from app.domain.questions import (
    NODE_NAMES,
    QUESTION_TYPE_LABELS,
    ExamBlueprint,
    QuestionGraphState,
)
from app.graphs.questions.prompts import PLANNER_SYSTEM_PROMPT
from app.graphs.questions.sanitizer import EDITORIAL_TITLE_RE, clean_and_sample_excerpt
from app.infrastructure import llm as llm_infra


async def index_slice(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo 0 (PageIndex Context): limpia preliminares editoriales y normaliza el recorte del libro."""
    raw_by_type = state.get("questions_by_type") or {}
    questions_by_type: dict[str, int] = {}

    if isinstance(raw_by_type, dict) and raw_by_type:
        remaining = 30
        for qtype, raw_qty in raw_by_type.items():
            if qtype not in QUESTION_TYPE_LABELS or remaining <= 0:
                continue
            qty = max(0, min(15, int(raw_qty or 0)))
            if qty <= 0:
                continue
            qty = min(qty, remaining)
            questions_by_type[qtype] = qty
            remaining -= qty

    if questions_by_type:
        selected = list(questions_by_type.keys())
        per_type = max(1, max(questions_by_type.values()))
    else:
        selected = [
            qtype
            for qtype in (state.get("question_types") or ["multiple_choice", "open_ended", "true_false"])
            if qtype in QUESTION_TYPE_LABELS
        ]
        if not selected:
            selected = ["multiple_choice"]

        per_type = max(1, min(10, int(state.get("questions_per_type") or 2)))
        if len(selected) * per_type > 30:
            per_type = max(1, 30 // len(selected))
        questions_by_type = {qtype: per_type for qtype in selected}

    page_start = int(state.get("page_start") or 1)
    page_end = max(page_start, int(state.get("page_end") or page_start))
    excerpt, removed_editorial = clean_and_sample_excerpt(state.get("context_excerpt") or "", 52000)

    raw_sections = [str(s).strip() for s in (state.get("section_titles") or []) if str(s).strip()]
    academic_sections = [s for s in raw_sections if not EDITORIAL_TITLE_RE.match(s)]
    section_titles = academic_sections or raw_sections

    images = list(state.get("images") or [])
    run_id = state.get("langsmith_run_id") or llm_infra.current_run_id()

    return {
        "source_title": state.get("source_title") or "Documento académico",
        "page_start": page_start,
        "page_end": page_end,
        "section_titles": section_titles,
        "context_excerpt": excerpt,
        "images": images,
        "question_types": selected,
        "questions_per_type": per_type,
        "questions_by_type": questions_by_type,
        "model_name": state.get("model_name") or get_default_gemini_model(),
        "langsmith_run_id": run_id,
        "traces": [
            {
                "node": "index_slice",
                "label": "Nodo PageIndex (Contexto acotado y limpio)",
                "status": "succeeded",
                "pages": f"{page_start}–{page_end}",
                "images_found": len(images),
                "editorial_blocks_filtered": removed_editorial,
                "tokens": 0,
                "langsmith_run_id": run_id,
            }
        ],
    }


async def plan_exam(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo 1 (Arquitecto de Examen): comprende el núcleo temático, descarta preliminares y reparte subtemas únicos por nodo."""
    model_name = state.get("model_name") or get_default_gemini_model()
    source_title = state.get("source_title") or "Documento académico"
    page_start = int(state.get("page_start") or 1)
    page_end = int(state.get("page_end") or page_start)
    selected = list(state.get("question_types") or ["multiple_choice"])
    per_type = max(1, int(state.get("questions_per_type") or 2))
    by_type = state.get("questions_by_type") or {}
    sections = state.get("section_titles") or []
    excerpt, _ = clean_and_sample_excerpt(state.get("context_excerpt") or "", 36000)
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    nodes_desc = "\n".join(
        f"- `{qtype}` ({QUESTION_TYPE_LABELS.get(qtype, qtype)}): {max(1, int(by_type.get(qtype, per_type)))} pregunta(s)"
        for qtype in selected
    )
    sections_line = ", ".join(sections[:12]) if sections else f"Páginas {page_start}–{page_end}"

    system_text = PLANNER_SYSTEM_PROMPT
    user_prompt = (
        f'Documento fuente: "{source_title}" (páginas {page_start} a {page_end}).\n'
        f"Secciones detectadas: {sections_line}.\n\n"
        f"Nodos que van a redactar preguntas en paralelo:\n{nodes_desc}\n\n"
        "Instrucciones obligatorias para diseñar el plan:\n"
        "1. Identifica el área disciplinar real y redacta un `content_summary` claro explicando los temas sustantivos que se enseñan.\n"
        "2. Detecta y lista en `excluded_editorial_notes` todo material editorial o meta-libro que NO debe evaluarse: "
        "editorial, marcas/portafolios comerciales (ej. Portafolio Mentor, Maya Ediciones), portada, créditos, ISBN, "
        "tabla de contenidos, guía 'Conoce tu libro', descripciones de secciones ('Apertura de unidad', 'Evaluación diagnóstica', 'Página de entrada de bloque').\n"
        "3. Crea exactamente UNA entrada en `assignments` por cada `question_type` listado arriba, usando la clave exacta.\n"
        "4. Asigna `focus_topics` COMPLETAMENTE DISTINTOS entre nodos (cero solapamiento) y al menos tantos subtemas o ángulos como preguntas pedidas por nodo.\n"
        "5. En `guidance`, indica cómo contextualizar las preguntas para que se entiendan por sí solas (explicando de qué tema/situación trata la pregunta, nunca '¿qué dice la página X?').\n\n"
        f"FRAGMENTOS RECUPERADOS:\n{excerpt}"
    )

    started = time.perf_counter()
    try:
        llm = llm_infra.build_llm(model_name)
        structured = llm.with_structured_output(ExamBlueprint, include_raw=True)
        result = await llm_infra.invoke(
            structured,
            [SystemMessage(content=system_text), HumanMessage(content=user_prompt)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: ExamBlueprint | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(raw_msg)
        plan_dict = parsed.model_dump() if parsed else None
    except Exception as exc:
        duration_ms = int((time.perf_counter() - started) * 1000)
        return {
            "exam_plan": None,
            "traces": [
                {
                    "node": "plan_exam",
                    "label": "Arquitecto de Examen (Planificación)",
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
                    "extracted_type": "LangGraph · Arquitecto de Examen",
                    "request_payload": {
                        "langsmith_run_id": run_id,
                        "node": "plan_exam",
                        "system": system_text,
                        "prompt": user_prompt[:4000],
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
        "exam_plan": plan_dict,
        "traces": [
            {
                "node": "plan_exam",
                "label": "Arquitecto de Examen (Planificación)",
                "status": "succeeded",
                "subject_area": (plan_dict or {}).get("subject_area", ""),
                "assignments": len((plan_dict or {}).get("assignments") or []),
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            {
                "provider": "gemini",
                "model": model_name,
                "extracted_type": "LangGraph · Arquitecto de Examen",
                "request_payload": {
                    "langsmith_run_id": run_id,
                    "node": "plan_exam",
                    "system": system_text,
                    "prompt": user_prompt[:4000],
                },
                "response_payload": {
                    "langsmith_run_id": run_id,
                    "exam_plan": plan_dict,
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


def route_question_nodes(state: QuestionGraphState) -> list[str]:
    """Enrutador paralelo de LangGraph hacia cada nodo de tipo de pregunta seleccionado."""
    selected = state.get("question_types") or ["multiple_choice"]
    targets = [NODE_NAMES[q] for q in selected if q in NODE_NAMES]
    return targets or ["node_multiple_choice"]
