from __future__ import annotations

import json
import time
from typing import Any

from langchain_core.messages import HumanMessage, SystemMessage

from app.core.config import get_default_gemini_model
from app.domain.study_plan import (
    METHODOLOGY_LABELS,
    BookOverviewOutput,
    ErcaStudyPlanOutput,
    ScopeSummaryOutput,
    StudyPlanGraphState,
    TurnIntentOutput,
)
from app.graphs.questions.sanitizer import clean_and_sample_excerpt
from app.graphs.study_plan.prompts import (
    BOOK_OVERVIEW_SYSTEM_PROMPT,
    ERCA_PLANNER_SYSTEM_PROMPT,
    INTENT_ROUTER_SYSTEM_PROMPT,
    SCOPE_SUMMARY_SYSTEM_PROMPT,
)
from app.infrastructure import llm as llm_infra


def _format_sections_catalog(sections: list[dict[str, Any]]) -> str:
    if not sections:
        return "Sin índice de unidades detectado (el docente puede indicar rango de páginas)."
    lines = []
    for sec in sections[:40]:
        lines.append(
            f"- [ID {sec.get('id')}] {sec.get('title')} (págs. {sec.get('page_start')}–{sec.get('page_end')})"
        )
    return "\n".join(lines)


def _format_history(history: list[dict[str, str]]) -> str:
    if not history:
        return "(sin historial previo)"
    lines = []
    for turn in history[-10:]:
        role = "Docente" if turn.get("role") == "user" else "Asistente"
        lines.append(f"{role}: {turn.get('content', '')[:800]}")
    return "\n".join(lines)


def _log_entry(
    *,
    model_name: str,
    extracted_type: str,
    node: str,
    run_id: str | None,
    prompt_tok: int,
    comp_tok: int,
    total_tok: int,
    duration_ms: int,
    status: str,
    response_payload: dict[str, Any],
) -> dict[str, Any]:
    return {
        "provider": "gemini",
        "model": model_name,
        "extracted_type": extracted_type,
        "request_payload": {"langsmith_run_id": run_id, "node": node},
        "response_payload": {"langsmith_run_id": run_id, **response_payload},
        "prompt_tokens": prompt_tok,
        "completion_tokens": comp_tok,
        "total_tokens": total_tok,
        "duration_ms": duration_ms,
        "status": status,
    }


def route_entry(state: StudyPlanGraphState) -> str:
    if state.get("mode") == "overview":
        return "generate_book_overview"
    if state.get("resolved_scope"):
        return "summarize_slice"
    return "classify_turn"


async def generate_book_overview(state: StudyPlanGraphState) -> dict[str, Any]:
    """Nodo inicial: lee estructura y muestra del libro, presenta resumen y pregunta páginas/unidad."""
    model_name = state.get("model_name") or get_default_gemini_model()
    book_title = state.get("book_title") or "Libro académico"
    methodology_key = state.get("methodology") or "erca"
    methodology_label = METHODOLOGY_LABELS.get(methodology_key, methodology_key.upper())
    page_count = int(state.get("page_count") or 1)
    sections_text = _format_sections_catalog(state.get("sections") or [])
    excerpt, _ = clean_and_sample_excerpt(state.get("sample_excerpt") or "", 14000)
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    user_prompt = (
        f'Libro seleccionado: "{book_title}" ({page_count} páginas).\n'
        f"Metodología elegida por el docente: {methodology_label}.\n\n"
        f"Unidades / secciones indexadas:\n{sections_text}\n\n"
        f"Muestra inicial del contenido:\n{excerpt}\n\n"
        "Genera:\n"
        "1. `subject_area`: asignatura y núcleo temático.\n"
        "2. `description`: descripción clara del libro.\n"
        "3. `welcome_message`: mensaje conversacional directo para el docente explicando de qué trata el libro, "
        "destacando 3-6 unidades o temas principales si existen y preguntando explícitamente: "
        "¿desde qué página hasta qué página o qué unidad deseas trabajar para preparar el resumen y la planificación?"
    )

    started = time.perf_counter()
    llm = llm_infra.build_llm(model_name)
    structured = llm.with_structured_output(BookOverviewOutput, include_raw=True)
    result = await structured.ainvoke(
        [SystemMessage(content=BOOK_OVERVIEW_SYSTEM_PROMPT), HumanMessage(content=user_prompt)]
    )
    duration_ms = int((time.perf_counter() - started) * 1000)
    parsed: BookOverviewOutput = result["parsed"]
    prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(result.get("raw"))

    return {
        "stage": "awaiting_scope",
        "action": "reply",
        "book_summary": f"{parsed.subject_area} — {parsed.description}",
        "assistant_message": parsed.welcome_message,
        "plan_updated": False,
        "total_tokens": total_tok,
        "traces": [
            {
                "node": "generate_book_overview",
                "label": "Resumen inicial del libro",
                "status": "succeeded",
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            _log_entry(
                model_name=model_name,
                extracted_type="LangGraph · Plan Estudio (Resumen Libro)",
                node="generate_book_overview",
                run_id=run_id,
                prompt_tok=prompt_tok,
                comp_tok=comp_tok,
                total_tok=total_tok,
                duration_ms=duration_ms,
                status="succeeded",
                response_payload={"subject_area": parsed.subject_area},
            )
        ],
    }


async def classify_turn(state: StudyPlanGraphState) -> dict[str, Any]:
    """Coordinador conversacional: interpreta el mensaje del docente según la etapa actual."""
    model_name = state.get("model_name") or get_default_gemini_model()
    stage = state.get("stage") or "awaiting_scope"
    page_count = int(state.get("page_count") or 1)
    sections_text = _format_sections_catalog(state.get("sections") or [])
    history_text = _format_history(state.get("history") or [])
    user_message = (state.get("user_message") or "").strip()
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    user_prompt = (
        f"Etapa actual (`stage`): {stage}\n"
        f"Libro: {state.get('book_title')} (páginas 1 a {page_count}).\n"
        f"Resumen del libro: {state.get('book_summary') or 'N/A'}\n"
        f"Resumen actual del tramo: {state.get('scope_summary') or '(aún no generado)'}\n"
        f"Plan ERCA actual generado: {'SÍ' if state.get('current_plan') else 'NO'}\n\n"
        f"Catálogo de unidades/secciones:\n{sections_text}\n\n"
        f"Historial reciente:\n{history_text}\n\n"
        f"ÚLTIMO MENSAJE DEL DOCENTE:\n{user_message}"
    )

    started = time.perf_counter()
    llm = llm_infra.build_llm(model_name)
    structured = llm.with_structured_output(TurnIntentOutput, include_raw=True)
    result = await structured.ainvoke(
        [SystemMessage(content=INTENT_ROUTER_SYSTEM_PROMPT), HumanMessage(content=user_prompt)]
    )
    duration_ms = int((time.perf_counter() - started) * 1000)
    parsed: TurnIntentOutput = result["parsed"]
    prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(result.get("raw"))

    valid_section_ids = {int(s["id"]) for s in (state.get("sections") or []) if "id" in s}
    filtered_sections = [sid for sid in parsed.section_ids if sid in valid_section_ids]

    page_start = parsed.page_start
    page_end = parsed.page_end
    if page_start is not None:
        page_start = max(1, min(page_count, int(page_start)))
    if page_end is not None:
        page_end = max(page_start or 1, min(page_count, int(page_end)))
    elif page_start is not None:
        page_end = page_start

    intent = parsed.intent
    # Guard against invalid transitions
    if intent == "approve_summary" and not state.get("scope_summary"):
        intent = "question"
    if intent == "revise_summary" and not state.get("scope_summary"):
        intent = "question"
    if intent == "revise_plan" and not state.get("current_plan"):
        intent = "approve_summary" if state.get("scope_summary") else "question"
    if intent == "select_scope" and page_start is None and not filtered_sections:
        intent = "question"

    updates: dict[str, Any] = {
        "intent": intent,
        "feedback": parsed.feedback or user_message,
        "assistant_message": parsed.reply,
        "total_tokens": int(state.get("total_tokens") or 0) + total_tok,
        "traces": [
            {
                "node": "classify_turn",
                "label": "Coordinador Conversacional",
                "status": "succeeded",
                "intent": intent,
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            _log_entry(
                model_name=model_name,
                extracted_type="LangGraph · Plan Estudio (Coordinador)",
                node="classify_turn",
                run_id=run_id,
                prompt_tok=prompt_tok,
                comp_tok=comp_tok,
                total_tok=total_tok,
                duration_ms=duration_ms,
                status="succeeded",
                response_payload={
                    "intent": intent,
                    "page_start": page_start,
                    "page_end": page_end,
                    "section_ids": filtered_sections,
                },
            )
        ],
    }

    if intent == "select_scope":
        updates["page_start"] = page_start
        updates["page_end"] = page_end
        updates["section_ids"] = filtered_sections
        updates["action"] = "fetch_scope"

    return updates


def route_after_classify(state: StudyPlanGraphState) -> str:
    intent = state.get("intent") or "question"
    if intent == "select_scope":
        if state.get("slice_excerpt") and state.get("resolved_scope"):
            return "summarize_slice"
        return "request_scope_chunks"
    if intent == "revise_summary":
        return "summarize_slice"
    if intent == "approve_summary":
        return "generate_erca_plan"
    if intent == "revise_plan":
        return "revise_erca_plan"
    return "answer_conversation"


async def request_scope_chunks(state: StudyPlanGraphState) -> dict[str, Any]:
    """Devuelve el contrato JSON de alcance para que el portal recupere los book_chunks exactos."""
    return {
        "action": "fetch_scope",
        "plan_updated": False,
    }


async def summarize_slice(state: StudyPlanGraphState) -> dict[str, Any]:
    """Genera o refina el resumen pedagógico del tramo elegido antes de ejecutar la planificación ERCA."""
    model_name = state.get("model_name") or get_default_gemini_model()
    methodology_key = state.get("methodology") or "erca"
    methodology_label = METHODOLOGY_LABELS.get(methodology_key, methodology_key.upper())
    excerpt, _ = clean_and_sample_excerpt(state.get("slice_excerpt") or "", 32000)
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    is_revision = state.get("intent") == "revise_summary" and bool(state.get("scope_summary"))
    scope_desc = f"páginas {state.get('page_start') or '?'} a {state.get('page_end') or '?'}"

    user_prompt = (
        f'Libro: "{state.get("book_title")}" ({scope_desc}).\n'
        f"Metodología objetivo: {methodology_label}.\n"
        + (
            f"\nRESUMEN ANTERIOR QUE EL DOCENTE REFUTÓ:\n{state.get('scope_summary')}\n"
            f"OBSERVACIONES DEL DOCENTE:\n{state.get('feedback') or state.get('user_message')}\n"
            if is_revision
            else ""
        )
        + f"\nFRAGMENTOS RECUPERADOS DEL LIBRO:\n{excerpt}\n\n"
        "Redacta un resumen pedagógico claro, fiel al contenido real del libro, con los conceptos clave, "
        "y termina preguntando explícitamente al docente si está de acuerdo para generar la planificación "
        f"{methodology_label} o si desea ajustar/refutar algo."
    )

    started = time.perf_counter()
    llm = llm_infra.build_llm(model_name)
    structured = llm.with_structured_output(ScopeSummaryOutput, include_raw=True)
    result = await structured.ainvoke(
        [SystemMessage(content=SCOPE_SUMMARY_SYSTEM_PROMPT), HumanMessage(content=user_prompt)]
    )
    duration_ms = int((time.perf_counter() - started) * 1000)
    parsed: ScopeSummaryOutput = result["parsed"]
    prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(result.get("raw"))

    summary_block = f"{parsed.scope_label}\n{parsed.summary_text}"
    if parsed.key_topics:
        summary_block += "\nTemas clave: " + ", ".join(parsed.key_topics)

    assistant_msg = (parsed.assistant_message or "").strip()
    if parsed.summary_text.strip() and parsed.summary_text.strip()[:40].lower() not in assistant_msg.lower():
        assistant_msg = f"{summary_block}\n\n{assistant_msg}".strip()

    return {
        "stage": "awaiting_summary_approval",
        "action": "reply",
        "scope_summary": summary_block,
        "assistant_message": assistant_msg,
        "plan_updated": False,
        "total_tokens": int(state.get("total_tokens") or 0) + total_tok,
        "traces": [
            {
                "node": "summarize_slice",
                "label": "Refinamiento de resumen" if is_revision else "Resumen del tramo elegido",
                "status": "succeeded",
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            _log_entry(
                model_name=model_name,
                extracted_type="LangGraph · Plan Estudio (Resumen Tramo)",
                node="summarize_slice",
                run_id=run_id,
                prompt_tok=prompt_tok,
                comp_tok=comp_tok,
                total_tok=total_tok,
                duration_ms=duration_ms,
                status="succeeded",
                response_payload={"scope_label": parsed.scope_label, "is_revision": is_revision},
            )
        ],
    }


def _format_erca_plan_for_chat(plan_dict: dict[str, Any], closing_note: str = "") -> str:
    lines: list[str] = []
    title = str(plan_dict.get("title") or "Plan de estudio ERCA").strip()
    scope = str(plan_dict.get("scope_label") or "").strip()
    duration = str(plan_dict.get("estimated_duration") or "").strip()
    header_meta = " · ".join(part for part in [scope, duration] if part)

    lines.append(f"PLANIFICACIÓN ERCA: {title}")
    if header_meta:
        lines.append(header_meta)

    objectives = [str(o).strip() for o in (plan_dict.get("learning_objectives") or []) if str(o).strip()]
    if objectives:
        lines.append("\nObjetivos de aprendizaje:")
        for obj in objectives:
            lines.append(f"• {obj}")

    for idx, phase in enumerate(plan_dict.get("phases") or [], start=1):
        name = str(phase.get("phase") or f"Fase {idx}").strip()
        mins = phase.get("duration_minutes") or 15
        lines.append(f"\n{idx}. {name.upper()} ({mins} min)")
        objective = str(phase.get("objective") or "").strip()
        if objective:
            lines.append(f"Objetivo: {objective}")
        activities = [str(a).strip() for a in (phase.get("activities") or []) if str(a).strip()]
        if activities:
            lines.append("Actividades:")
            for act in activities:
                lines.append(f"  - {act}")
        resources = [str(r).strip() for r in (phase.get("resources") or []) if str(r).strip()]
        if resources:
            lines.append("Recursos: " + ", ".join(resources))
        evidence = str(phase.get("evidence") or "").strip()
        if evidence:
            lines.append(f"Evidencia: {evidence}")

    assessment = str(plan_dict.get("assessment_strategy") or "").strip()
    if assessment:
        lines.append(f"\nEvaluación:\n{assessment}")

    if closing_note.strip():
        lines.append(f"\n{closing_note.strip()}")

    return "\n".join(lines)


async def generate_erca_plan(state: StudyPlanGraphState) -> dict[str, Any]:
    """Subagente Planificador ERCA: genera el plan de estudio estructurado en JSON."""
    model_name = state.get("model_name") or get_default_gemini_model()
    excerpt, _ = clean_and_sample_excerpt(state.get("slice_excerpt") or "", 32000)
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    user_prompt = (
        f'Libro: "{state.get("book_title")}" (págs. {state.get("page_start") or "?"}–{state.get("page_end") or "?"}).\n'
        "Metodología: ERCA (Experiencia, Reflexión, Conceptualización, Aplicación).\n\n"
        f"RESUMEN VALIDADO POR EL DOCENTE:\n{state.get('scope_summary')}\n\n"
        f"CONTENIDO REAL DEL LIBRO:\n{excerpt}\n\n"
        "Genera la planificación completa con las 4 fases ERCA en orden exacto "
        "(Experiencia, Reflexión, Conceptualización, Aplicación), actividades concretas, "
        "tiempos en minutos, recursos con referencia a páginas, evidencias y estrategia de evaluación."
    )

    started = time.perf_counter()
    llm = llm_infra.build_llm(model_name)
    structured = llm.with_structured_output(ErcaStudyPlanOutput, include_raw=True)
    result = await structured.ainvoke(
        [SystemMessage(content=ERCA_PLANNER_SYSTEM_PROMPT), HumanMessage(content=user_prompt)]
    )
    duration_ms = int((time.perf_counter() - started) * 1000)
    parsed: ErcaStudyPlanOutput = result["parsed"]
    prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(result.get("raw"))

    plan_dict = parsed.model_dump(exclude={"assistant_message"})
    full_chat_plan = _format_erca_plan_for_chat(plan_dict, parsed.assistant_message)

    return {
        "stage": "plan_generated",
        "action": "reply",
        "plan_json": plan_dict,
        "current_plan": plan_dict,
        "plan_updated": True,
        "assistant_message": full_chat_plan,
        "total_tokens": int(state.get("total_tokens") or 0) + total_tok,
        "traces": [
            {
                "node": "generate_erca_plan",
                "label": "Planificador ERCA",
                "status": "succeeded",
                "phases": len(plan_dict.get("phases") or []),
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            _log_entry(
                model_name=model_name,
                extracted_type="LangGraph · Plan Estudio (ERCA)",
                node="generate_erca_plan",
                run_id=run_id,
                prompt_tok=prompt_tok,
                comp_tok=comp_tok,
                total_tok=total_tok,
                duration_ms=duration_ms,
                status="succeeded",
                response_payload={"title": parsed.title, "phases": len(parsed.phases)},
            )
        ],
    }


async def revise_erca_plan(state: StudyPlanGraphState) -> dict[str, Any]:
    """Bucle de refutación Human-in-the-loop: ajusta el plan ERCA actual según el feedback del docente."""
    model_name = state.get("model_name") or get_default_gemini_model()
    excerpt, _ = clean_and_sample_excerpt(state.get("slice_excerpt") or "", 24000)
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    user_prompt = (
        f'Libro: "{state.get("book_title")}" (págs. {state.get("page_start") or "?"}–{state.get("page_end") or "?"}).\n'
        "Metodología: ERCA.\n\n"
        f"PLAN ERCA ACTUAL (JSON):\n{json.dumps(state.get('current_plan') or {}, ensure_ascii=False)}\n\n"
        f"REFUTACIÓN / AJUSTE PEDIDO POR EL DOCENTE:\n{state.get('feedback') or state.get('user_message')}\n\n"
        f"TEXTO DE REFERENCIA DEL LIBRO:\n{excerpt}\n\n"
        "Aplica fielmente los cambios solicitados por el docente manteniendo las 4 fases ERCA completas y coherentes, "
        "y en `assistant_message` explica brevemente qué se ajustó preguntando si desea algún cambio adicional."
    )

    started = time.perf_counter()
    llm = llm_infra.build_llm(model_name)
    structured = llm.with_structured_output(ErcaStudyPlanOutput, include_raw=True)
    result = await structured.ainvoke(
        [SystemMessage(content=ERCA_PLANNER_SYSTEM_PROMPT), HumanMessage(content=user_prompt)]
    )
    duration_ms = int((time.perf_counter() - started) * 1000)
    parsed: ErcaStudyPlanOutput = result["parsed"]
    prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(result.get("raw"))

    plan_dict = parsed.model_dump(exclude={"assistant_message"})
    full_chat_plan = _format_erca_plan_for_chat(plan_dict, parsed.assistant_message)

    return {
        "stage": "plan_generated",
        "action": "reply",
        "plan_json": plan_dict,
        "current_plan": plan_dict,
        "plan_updated": True,
        "assistant_message": full_chat_plan,
        "total_tokens": int(state.get("total_tokens") or 0) + total_tok,
        "traces": [
            {
                "node": "revise_erca_plan",
                "label": "Refinamiento Plan ERCA",
                "status": "succeeded",
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            _log_entry(
                model_name=model_name,
                extracted_type="LangGraph · Plan Estudio (Refinamiento ERCA)",
                node="revise_erca_plan",
                run_id=run_id,
                prompt_tok=prompt_tok,
                comp_tok=comp_tok,
                total_tok=total_tok,
                duration_ms=duration_ms,
                status="succeeded",
                response_payload={"title": parsed.title},
            )
        ],
    }


async def answer_conversation(state: StudyPlanGraphState) -> dict[str, Any]:
    """Responde dudas generales o pide aclaración de páginas sin perder el contexto del hilo."""
    reply = (state.get("assistant_message") or "").strip()
    if not reply:
        stage = state.get("stage") or "awaiting_scope"
        if stage == "awaiting_scope":
            reply = (
                "Indícame de qué página a qué página o qué unidad del libro quieres trabajar "
                "para preparar primero el resumen y luego tu planificación ERCA."
            )
        elif stage == "awaiting_summary_approval":
            reply = (
                "¿Te parece bien el resumen actual para generar la planificación ERCA, "
                "o prefieres que ajustemos algún punto o cambiemos de páginas?"
            )
        else:
            reply = (
                "Tu planificación ERCA ya está lista. Puedes pedirme ajustar cualquier fase "
                "(Experiencia, Reflexión, Conceptualización o Aplicación) o elegir otra unidad del libro."
            )
    return {
        "action": "reply",
        "assistant_message": reply,
        "plan_updated": False,
    }
