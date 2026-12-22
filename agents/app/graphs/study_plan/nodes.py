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
    StudyDocumentOutput,
    StudyPlanGraphState,
    TurnIntentOutput,
)
from app.graphs.questions.sanitizer import clean_and_sample_excerpt
from app.graphs.study_plan.prompts import (
    BOOK_OVERVIEW_SYSTEM_PROMPT,
    DOCUMENT_GENERATOR_SYSTEM_PROMPT,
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
    if intent == "generate_document" and not (
        state.get("current_plan") or state.get("scope_summary") or state.get("slice_excerpt")
    ):
        intent = "question"
    if intent == "select_scope" and page_start is None and not filtered_sections:
        intent = "question"

    updates: dict[str, Any] = {
        "intent": intent,
        "document_kind": parsed.document_kind,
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
    if intent == "generate_document":
        return "generate_document"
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

    summary_block = parsed.summary_text.strip()
    assistant_msg = (parsed.assistant_message or "").strip()
    if summary_block and summary_block[:40].lower() not in assistant_msg.lower():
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
    sections: list[str] = []
    title = str(plan_dict.get("title") or "Plan de estudio").strip()
    subject = str(plan_dict.get("subject_area") or "").strip()
    duration = str(plan_dict.get("estimated_duration") or "").strip()

    header_lines = [f"PLAN DE ESTUDIO: {title}"]
    meta_parts = [p for p in [subject, "Metodología ERCA", duration] if p]
    if meta_parts:
        header_lines.append(" | ".join(meta_parts))
    sections.append("\n".join(header_lines))

    raw_objectives = plan_dict.get("learning_objectives")
    if isinstance(raw_objectives, list):
        objectives_text = " ".join(str(o).strip() for o in raw_objectives if str(o).strip())
    else:
        objectives_text = str(raw_objectives or "").strip()
    if objectives_text:
        sections.append(f"Objetivo de aprendizaje\n{objectives_text}")

    for phase in plan_dict.get("phases") or []:
        name = str(phase.get("phase") or "").strip()
        mins = phase.get("duration_minutes") or 15
        objective = str(phase.get("objective") or "").strip()
        development = str(phase.get("development") or "").strip()
        if not development:
            acts = [str(a).strip() for a in (phase.get("activities") or []) if str(a).strip()]
            development = " ".join(acts)

        body_parts = [p for p in [objective, development] if p]
        sections.append(f"{name} ({mins} minutos)\n" + "\n".join(body_parts))

    assessment = str(plan_dict.get("assessment_strategy") or "").strip()
    if assessment:
        sections.append(f"Evaluación\n{assessment}")

    if closing_note.strip():
        sections.append(closing_note.strip())

    return "\n\n".join(sections)


async def generate_erca_plan(state: StudyPlanGraphState) -> dict[str, Any]:
    """Subagente Planificador ERCA: genera el plan de estudio escrito en prosa estructurada."""
    model_name = state.get("model_name") or get_default_gemini_model()
    excerpt, _ = clean_and_sample_excerpt(state.get("slice_excerpt") or "", 32000)
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

    user_prompt = (
        f'Asignatura / libro de referencia: "{state.get("book_title")}".\n'
        "Metodología: ERCA (Experiencia, Reflexión, Conceptualización, Aplicación).\n\n"
        f"RESUMEN VALIDADO POR EL DOCENTE:\n{state.get('scope_summary')}\n\n"
        f"CONTENIDO ACADÉMICO BASE:\n{excerpt}\n\n"
        "Redacta el plan de estudio como un documento escrito limpio en párrafos fluidos, "
        "con las 4 fases ERCA en orden exacto (Experiencia, Reflexión, Conceptualización, Aplicación). "
        "No uses viñetas, guiones, íconos ni emojis. No menciones números de página, capítulos ni de dónde se extrae la información, "
        "y no incluyas sección de evidencia."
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
        f'Asignatura / libro de referencia: "{state.get("book_title")}".\n'
        "Metodología: ERCA.\n\n"
        f"PLAN ERCA ACTUAL (JSON):\n{json.dumps(state.get('current_plan') or {}, ensure_ascii=False)}\n\n"
        f"REFUTACIÓN / AJUSTE PEDIDO POR EL DOCENTE:\n{state.get('feedback') or state.get('user_message')}\n\n"
        f"CONTENIDO ACADÉMICO BASE:\n{excerpt}\n\n"
        "Aplica fielmente los cambios solicitados manteniendo las 4 fases ERCA redactadas en párrafos escritos limpios, "
        "sin viñetas, sin íconos, sin mencionar números de página y sin apartado de evidencia."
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


def _format_images_catalog(images: list[dict[str, Any]]) -> str:
    if not images:
        return "(sin figuras disponibles en este tramo)"
    lines = []
    for img in images[:24]:
        lines.append(
            f"- [IMG {img.get('id')}] Pág. {img.get('page_number', '?')}: {img.get('caption') or 'Figura del libro'}"
        )
    return "\n".join(lines)


def _format_document_for_chat(doc_dict: dict[str, Any], closing_note: str = "") -> str:
    kind_labels = {
        "exam": "Evaluación imprimible",
        "worksheet": "Taller / Hoja de actividades",
        "study_guide": "Guía de estudio",
        "study_plan_doc": "Documento de planificación ERCA",
    }
    kind_label = kind_labels.get(str(doc_dict.get("document_kind") or "exam"), "Documento pedagógico")
    title = str(doc_dict.get("title") or kind_label).strip()
    duration = str(doc_dict.get("estimated_duration") or "").strip()
    sections = doc_dict.get("sections") or []
    total_items = sum(len(s.get("items") or []) for s in sections if isinstance(s, dict))

    lines = [f"DOCUMENTO GENERADO ({kind_label}): {title}"]
    meta = [p for p in [str(doc_dict.get("subject_area") or "").strip(), duration] if p]
    if meta:
        lines.append(" | ".join(meta))
    lines.append(
        f"Incluye {len(sections)} secciones"
        + (f" y {total_items} actividades/preguntas." if total_items > 0 else ".")
    )
    if closing_note.strip():
        lines.append(closing_note.strip())
    return "\n\n".join(lines)


async def generate_document(state: StudyPlanGraphState) -> dict[str, Any]:
    """Nodo dedicado: compila un documento imprimible estructurado (examen, taller o guía) para exportar a PDF/DOCX."""
    model_name = state.get("model_name") or get_default_gemini_model()
    excerpt, _ = clean_and_sample_excerpt(state.get("slice_excerpt") or "", 28000)
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")
    available_images = state.get("available_images") or []
    valid_image_ids = {int(img["id"]) for img in available_images if "id" in img}
    requested_kind = state.get("document_kind") or "exam"

    user_prompt = (
        f'Asignatura / libro: "{state.get("book_title")}".\n'
        f"Tipo de documento solicitado: {requested_kind}.\n"
        f"SOLICITUD DEL DOCENTE:\n{state.get('feedback') or state.get('user_message')}\n\n"
        + (
            f"PLAN ERCA ACTUAL (JSON):\n{json.dumps(state.get('current_plan'), ensure_ascii=False)}\n\n"
            if state.get("current_plan")
            else ""
        )
        + (
            f"RESUMEN DEL TRAMO:\n{state.get('scope_summary')}\n\n"
            if state.get("scope_summary")
            else ""
        )
        + f"FIGURAS DISPONIBLES DEL LIBRO (usa solo IDs válidos si aportan a una pregunta/sección):\n{_format_images_catalog(available_images)}\n\n"
        + f"CONTENIDO ACADÉMICO BASE:\n{excerpt}\n\n"
        "Genera el documento estructurado listo para exportar a PDF y Word para entregar a los estudiantes, "
        "incluyendo consignas claras, ítems o actividades concretas y clave de respuestas para el docente."
    )

    started = time.perf_counter()
    llm = llm_infra.build_llm(model_name)
    structured = llm.with_structured_output(StudyDocumentOutput, include_raw=True)
    result = await structured.ainvoke(
        [SystemMessage(content=DOCUMENT_GENERATOR_SYSTEM_PROMPT), HumanMessage(content=user_prompt)]
    )
    duration_ms = int((time.perf_counter() - started) * 1000)
    parsed: StudyDocumentOutput = result["parsed"]
    prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(result.get("raw"))

    doc_dict = parsed.model_dump(exclude={"assistant_message"})
    for sec in doc_dict.get("sections") or []:
        if isinstance(sec, dict):
            sec["image_ids"] = [int(i) for i in (sec.get("image_ids") or []) if int(i) in valid_image_ids][:4]

    chat_summary = _format_document_for_chat(doc_dict, parsed.assistant_message)

    return {
        "stage": state.get("stage") or "plan_generated",
        "action": "reply",
        "generated_document": doc_dict,
        "document_updated": True,
        "plan_updated": False,
        "assistant_message": chat_summary,
        "total_tokens": int(state.get("total_tokens") or 0) + total_tok,
        "traces": [
            {
                "node": "generate_document",
                "label": "Generador de Documentos Imprimibles",
                "status": "succeeded",
                "document_kind": doc_dict.get("document_kind"),
                "sections": len(doc_dict.get("sections") or []),
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            _log_entry(
                model_name=model_name,
                extracted_type="LangGraph · Plan Estudio (Documento Imprimible)",
                node="generate_document",
                run_id=run_id,
                prompt_tok=prompt_tok,
                comp_tok=comp_tok,
                total_tok=total_tok,
                duration_ms=duration_ms,
                status="succeeded",
                response_payload={
                    "title": parsed.title,
                    "document_kind": parsed.document_kind,
                    "sections": len(parsed.sections),
                },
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
