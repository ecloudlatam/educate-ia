from __future__ import annotations

import json
import operator
import os
import re
import time
from typing import Annotated, Any, TypedDict

from langchain_core.messages import HumanMessage, SystemMessage
from langchain_google_genai import ChatGoogleGenerativeAI
from langgraph.graph import END, START, StateGraph
from langsmith.run_helpers import get_current_run_tree
from pydantic import BaseModel, Field

QUESTION_TYPE_LABELS: dict[str, str] = {
    "multiple_choice": "Selectivas / Opción múltiple (A, B, C, D)",
    "open_ended": "Abiertas con respuesta esperada",
    "true_false": "Verdadero o falso (con justificación)",
    "fill_blank": "Completar espacios en blanco",
    "matching": "Unir con línea / Relacionar columnas",
    "sequence": "Secuencia lógica / Ordenamiento secuencial",
    "image_choice": "Opción con imágenes del libro (marcar con X)",
}

NODE_NAMES: dict[str, str] = {
    "multiple_choice": "node_multiple_choice",
    "open_ended": "node_open_ended",
    "true_false": "node_true_false",
    "fill_blank": "node_fill_blank",
    "matching": "node_matching",
    "sequence": "node_sequence",
    "image_choice": "node_image_choice",
}


class GeneratedTextQuestion(BaseModel):
    topic: str = Field(description="Concepto o subtema evaluado.")
    page_ref: int = Field(default=1, description="Número de página de referencia.")
    compiled_question: str = Field(
        description="Enunciado completo en UNA SOLA LÍNEA de máximo 440 caracteres."
    )
    compiled_answer: str = Field(
        description="Respuesta correcta y justificación breve en UNA SOLA LÍNEA."
    )
    options: list[str] = Field(default_factory=list, description="Opciones o pares cuando aplique.")


class GeneratedTextBatch(BaseModel):
    items: list[GeneratedTextQuestion]


class GeneratedImageQuestion(BaseModel):
    prompt_stem: str = Field(
        description="Consigna 'Seleccione la imagen correcta con una X...' en una línea."
    )
    correct_slot: str = Field(description="Identificador exacto de la figura correcta, p. ej. IMG_1.")
    explanation: str = Field(description="Por qué esa figura del libro es la correcta.")
    slot_descriptions: list[str] = Field(
        default_factory=list,
        description="Descripción breve de cada figura analizada.",
    )


class GeneratedImageBatch(BaseModel):
    items: list[GeneratedImageQuestion]


class GeneratedScenario(BaseModel):
    body: str = Field(description="Situación realista, rol del estudiante y problema a resolver.")
    goal: str = Field(description="Objetivo concreto que debe demostrar el participante.")


class QuestionGraphState(TypedDict, total=False):
    source_material_id: int
    source_title: str
    institution_id: int | None
    group_id: int | None
    user_id: int | None
    page_start: int
    page_end: int
    section_titles: list[str]
    context_excerpt: str
    images: list[dict[str, Any]]
    question_types: list[str]
    questions_per_type: int
    create_scenario: bool
    model_name: str
    items: Annotated[list[dict[str, Any]], operator.add]
    traces: Annotated[list[dict[str, Any]], operator.add]
    consumption_logs: Annotated[list[dict[str, Any]], operator.add]
    scenario: dict[str, str] | None
    compiled_body: str
    compiled_expected: str
    total_tokens: int
    langsmith_run_id: str | None


def _single_line(text: str, max_chars: int) -> str:
    cleaned = re.sub(r"\s+", " ", (text or "").strip())
    if len(cleaned) > max_chars:
        return cleaned[: max_chars - 1].rstrip() + "…"
    return cleaned


def _current_run_id() -> str | None:
    try:
        tree = get_current_run_tree()
        if tree and getattr(tree, "id", None):
            return str(tree.id)
    except Exception:
        return None
    return None


def _build_llm(model_name: str | None = None) -> ChatGoogleGenerativeAI:
    api_key = os.getenv("GEMINI_API_KEY") or os.getenv("GOOGLE_API_KEY")
    if not api_key:
        raise RuntimeError("Configura GEMINI_API_KEY en el servicio agents para ejecutar LangGraph.")
    resolved_model = model_name or os.getenv("GEMINI_MODEL") or "gemini-2.5-flash"
    return ChatGoogleGenerativeAI(
        model=resolved_model,
        google_api_key=api_key,
        temperature=0.25,
    )


def _extract_tokens(raw_msg: Any) -> tuple[int, int, int]:
    usage = getattr(raw_msg, "usage_metadata", None) or {}
    if isinstance(usage, dict):
        prompt_tok = int(usage.get("input_tokens", 0) or 0)
        comp_tok = int(usage.get("output_tokens", 0) or 0)
        total_tok = int(usage.get("total_tokens", 0) or (prompt_tok + comp_tok))
        return prompt_tok, comp_tok, total_tok
    return 0, 0, 0


async def index_slice(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo 0 (PageIndex Context): normaliza el recorte de capítulos/páginas e imágenes del libro."""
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

    page_start = int(state.get("page_start") or 1)
    page_end = max(page_start, int(state.get("page_end") or page_start))
    excerpt = (state.get("context_excerpt") or "").strip()[:52000]
    images = list(state.get("images") or [])
    run_id = state.get("langsmith_run_id") or _current_run_id()

    return {
        "source_title": state.get("source_title") or "Documento académico",
        "page_start": page_start,
        "page_end": page_end,
        "context_excerpt": excerpt,
        "images": images,
        "question_types": selected,
        "questions_per_type": per_type,
        "model_name": state.get("model_name") or os.getenv("GEMINI_MODEL") or "gemini-2.5-flash",
        "langsmith_run_id": run_id,
        "traces": [
            {
                "node": "index_slice",
                "label": "Nodo PageIndex (Contexto acotado)",
                "status": "succeeded",
                "pages": f"{page_start}–{page_end}",
                "images_found": len(images),
                "tokens": 0,
                "langsmith_run_id": run_id,
            }
        ],
    }


def route_question_nodes(state: QuestionGraphState) -> list[str]:
    """Enrutador paralelo de LangGraph hacia cada nodo de tipo de pregunta seleccionado."""
    selected = state.get("question_types") or ["multiple_choice"]
    targets = [NODE_NAMES[q] for q in selected if q in NODE_NAMES]
    return targets or ["node_multiple_choice"]


def _type_instructions(qtype: str) -> str:
    return {
        "multiple_choice": (
            "Genera preguntas de OPCIÓN MÚLTIPLE con 4 alternativas claras (A, B, C, D) "
            "incluidas dentro de `compiled_question` y una única respuesta correcta en `compiled_answer`."
        ),
        "open_ended": (
            "Genera preguntas ABIERTAS analíticas o conceptuales que puedan responderse en 60 segundos "
            "y su solución esperada en `compiled_answer`."
        ),
        "true_false": (
            "Genera afirmaciones de VERDADERO O FALSO donde el participante indique si es Verdadero o Falso "
            "y justifique brevemente según el texto."
        ),
        "fill_blank": (
            "Genera enunciados de COMPLETAR usando '_____' en el concepto clave faltante e indica el término "
            "exacto en `compiled_answer`."
        ),
        "matching": (
            "Genera ejercicios de UNIR CON LÍNEA / RELACIONAR COLUMNAS con 3 pares numerados (1, 2, 3) "
            "y letras desordenadas (a, b, c) en una sola línea."
        ),
        "sequence": (
            "Genera ejercicios de SECUENCIA LÓGICA presentando 3 o 4 pasos desordenados con etiquetas "
            "[A], [B], [C]... para indicar el orden correcto."
        ),
    }.get(qtype, "Genera preguntas académicas precisas basadas únicamente en el texto.")


async def _run_text_node(state: QuestionGraphState, qtype: str) -> dict[str, Any]:
    label = QUESTION_TYPE_LABELS[qtype]
    count = max(1, int(state.get("questions_per_type") or 2))
    model_name = state.get("model_name") or os.getenv("GEMINI_MODEL", "gemini-2.5-flash")
    source_title = state.get("source_title") or "Documento académico"
    page_start = int(state.get("page_start") or 1)
    page_end = int(state.get("page_end") or page_start)
    excerpt = state.get("context_excerpt") or ""
    run_id = _current_run_id() or state.get("langsmith_run_id")

    system_text = (
        "Eres un diseñador curricular universitario riguroso dentro de un grafo LangGraph. "
        "Responde únicamente con datos respaldados por el texto proporcionado, en español."
    )
    user_prompt = (
        f'Actúas como el nodo especializado "{label}".\n'
        f"Documento fuente: {source_title} (páginas {page_start} a {page_end}).\n\n"
        f"Instrucción del nodo:\n{_type_instructions(qtype)}\n"
        f"Cantidad exacta solicitada: {count}.\n"
        "Reglas estrictas:\n"
        "1. Usa ÚNICAMENTE información presente en el fragmento recuperado debajo.\n"
        "2. `compiled_question` debe ir en UNA SOLA LÍNEA de máximo 440 caracteres.\n"
        "3. `compiled_answer` debe ir en UNA SOLA LÍNEA con la respuesta correcta y página.\n\n"
        f"FRAGMENTOS RECUPERADOS POR PAGEINDEX:\n{excerpt}"
    )

    started = time.perf_counter()
    try:
        llm = _build_llm(model_name)
        structured = llm.with_structured_output(GeneratedTextBatch, include_raw=True)
        result = await structured.ainvoke(
            [SystemMessage(content=system_text), HumanMessage(content=user_prompt)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: GeneratedTextBatch | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = _extract_tokens(raw_msg)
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
        q_line = _single_line(entry.get("compiled_question", ""), 480)
        a_line = _single_line(entry.get("compiled_answer", "-"), 850) or "-"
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


async def node_image_choice(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo visual multimodal: usa exclusivamente diagramas reales extraídos del PDF por LlamaParse."""
    label = QUESTION_TYPE_LABELS["image_choice"]
    images = list(state.get("images") or [])[:4]
    run_id = _current_run_id() or state.get("langsmith_run_id")

    loaded: dict[str, dict[str, Any]] = {}
    for idx, img in enumerate(images):
        b64 = img.get("data_base64")
        if not b64:
            continue
        slot = f"IMG_{idx + 1}"
        loaded[slot] = {
            "id": int(img.get("id") or (idx + 1)),
            "page_number": int(img.get("page_number") or 1),
            "filename": str(img.get("filename") or f"figura_{idx + 1}.png"),
            "mime_type": str(img.get("mime_type") or "image/png"),
            "data_base64": str(b64),
        }

    if not loaded:
        return {
            "traces": [
                {
                    "node": "image_choice",
                    "label": label,
                    "status": "skipped_no_images",
                    "count": 0,
                    "tokens": 0,
                    "note": "No hay figuras extraídas por LlamaParse en el rango seleccionado.",
                    "langsmith_run_id": run_id,
                }
            ]
        }

    count = min(max(1, int(state.get("questions_per_type") or 1)), len(loaded))
    model_name = state.get("model_name") or os.getenv("GEMINI_MODEL", "gemini-2.5-flash")
    excerpt = (state.get("context_excerpt") or "")[:18000]

    catalog_lines = [
        f"- {slot} (página {meta['page_number']}, archivo {meta['filename']})"
        for slot, meta in loaded.items()
    ]
    prompt_text = (
        f'Actúas como el nodo visual "{label}" en LangGraph.\n'
        "Figuras reales extraídas del PDF del libro:\n"
        + "\n".join(catalog_lines)
        + f"\n\nRedacta {count} pregunta(s) del tipo 'Seleccione la imagen correcta con una X' "
        "indicando cuál identificador exacto (`IMG_1`, `IMG_2`...) lleva la `[X]`.\n\n"
        f"CONTEXTO DEL CAPÍTULO:\n{excerpt}"
    )

    human_content: list[dict[str, Any]] = []
    for slot, meta in loaded.items():
        human_content.append(
            {"type": "text", "text": f"{slot} (página {meta['page_number']}, {meta['filename']})"}
        )
        human_content.append(
            {
                "type": "image_url",
                "image_url": {"url": f"data:{meta['mime_type']};base64,{meta['data_base64']}"},
            }
        )
    human_content.append({"type": "text", "text": prompt_text})

    system_text = "Analizas diagramas académicos reales extraídos de libros en español."
    sanitized_request = {
        "langsmith_run_id": run_id,
        "node": "node_image_choice",
        "images": [
            {
                "slot": slot,
                "page_number": meta["page_number"],
                "filename": meta["filename"],
                "data": f"[base64 imagen omitida en log · ~{int(len(meta['data_base64']) * 0.75)} bytes]",
            }
            for slot, meta in loaded.items()
        ],
        "prompt": prompt_text,
    }

    started = time.perf_counter()
    try:
        llm = _build_llm(model_name)
        structured = llm.with_structured_output(GeneratedImageBatch, include_raw=True)
        result = await structured.ainvoke(
            [SystemMessage(content=system_text), HumanMessage(content=human_content)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: GeneratedImageBatch | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = _extract_tokens(raw_msg)
        raw_items = [item.model_dump() for item in (parsed.items if parsed else [])]
    except Exception as exc:
        duration_ms = int((time.perf_counter() - started) * 1000)
        return {
            "traces": [
                {
                    "node": "image_choice",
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
                    "request_payload": sanitized_request,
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
    first_slot = next(iter(loaded.keys()))
    for entry in raw_items[:count]:
        stem = _single_line(entry.get("prompt_stem", ""), 320)
        if not stem:
            continue
        correct_slot = entry.get("correct_slot") or first_slot
        if correct_slot not in loaded:
            correct_slot = first_slot

        image_options = []
        inline_choices = []
        for slot, meta in loaded.items():
            is_correct = slot == correct_slot
            image_options.append(
                {
                    "slot": slot,
                    "image_id": meta["id"],
                    "page_number": meta["page_number"],
                    "filename": meta["filename"],
                    "marked_x": is_correct,
                }
            )
            inline_choices.append(f"[ ] {slot} (pág. {meta['page_number']})")

        correct_meta = loaded[correct_slot]
        explanation = _single_line(entry.get("explanation", ""), 500)
        built_items.append(
            {
                "type": "image_choice",
                "type_label": label,
                "topic": f"Selección visual pág. {correct_meta['page_number']}",
                "page_ref": correct_meta["page_number"],
                "compiled_question": _single_line(f"{stem} {' | '.join(inline_choices)}", 480),
                "compiled_answer": _single_line(
                    f"[X] {correct_slot} (Figura pág. {correct_meta['page_number']}: {correct_meta['filename']}) — {explanation}",
                    850,
                ),
                "options": entry.get("slot_descriptions") or [],
                "image_options": image_options,
            }
        )

    return {
        "items": built_items,
        "traces": [
            {
                "node": "image_choice",
                "label": label,
                "status": "succeeded",
                "count": len(built_items),
                "images_sent": len(loaded),
                "tokens": total_tok,
                "langsmith_run_id": run_id,
            }
        ],
        "consumption_logs": [
            {
                "provider": "gemini",
                "model": model_name,
                "extracted_type": f"LangGraph · {label}",
                "request_payload": sanitized_request,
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


async def join_questions(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo de sincronización (Fan-In) tras ejecutar los nodos paralelos de preguntas."""
    return {}


def route_after_questions(state: QuestionGraphState) -> str:
    if state.get("create_scenario"):
        return "node_scenario"
    return "compile_material"


async def node_scenario(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo generador de Escenario académico para la Biblioteca y Evaluaciones."""
    model_name = state.get("model_name") or os.getenv("GEMINI_MODEL", "gemini-2.5-flash")
    source_title = state.get("source_title") or "Documento académico"
    sections = state.get("section_titles") or []
    topics = ", ".join(sections[:8]) if sections else f"Páginas {state.get('page_start', 1)}–{state.get('page_end', 1)}"
    excerpt = (state.get("context_excerpt") or "")[:16000]
    run_id = _current_run_id() or state.get("langsmith_run_id")

    system_text = "Diseñas escenarios prácticos de evaluación académica claros y aplicables en español."
    prompt_text = (
        f'Diseña un escenario práctico de evaluación basado en "{source_title}" ({topics}).\n'
        "Devuelve `body` (situación realista, rol del estudiante y caso a resolver, máx. 1 200 caracteres) "
        "y `goal` (objetivo observable al finalizar, máx. 350 caracteres).\n\n"
        f"CONTENIDO DE REFERENCIA:\n{excerpt}"
    )

    started = time.perf_counter()
    try:
        llm = _build_llm(model_name)
        structured = llm.with_structured_output(GeneratedScenario, include_raw=True)
        result = await structured.ainvoke(
            [SystemMessage(content=system_text), HumanMessage(content=prompt_text)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: GeneratedScenario | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = _extract_tokens(raw_msg)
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
    """Nodo final: consolida las preguntas ordenadas por tipo (máx. 30) y suma tokens totales."""
    order = list(QUESTION_TYPE_LABELS.keys())
    raw_items = list(state.get("items") or [])
    raw_items.sort(key=lambda item: order.index(item.get("type")) if item.get("type") in order else 99)
    capped = raw_items[:30]

    questions = [_single_line(item.get("compiled_question", ""), 490) for item in capped]
    answers = [_single_line(item.get("compiled_answer", "-"), 900) or "-" for item in capped]
    logs = list(state.get("consumption_logs") or [])
    total_tokens = sum(int(entry.get("total_tokens") or 0) for entry in logs)

    return {
        "compiled_body": "\n".join(questions),
        "compiled_expected": "\n".join(answers),
        "total_tokens": total_tokens,
    }


def build_question_graph():
    builder = StateGraph(QuestionGraphState)

    builder.add_node("index_slice", index_slice)
    builder.add_node("node_multiple_choice", node_multiple_choice)
    builder.add_node("node_open_ended", node_open_ended)
    builder.add_node("node_true_false", node_true_false)
    builder.add_node("node_fill_blank", node_fill_blank)
    builder.add_node("node_matching", node_matching)
    builder.add_node("node_sequence", node_sequence)
    builder.add_node("node_image_choice", node_image_choice)
    builder.add_node("join_questions", join_questions)
    builder.add_node("node_scenario", node_scenario)
    builder.add_node("compile_material", compile_material)

    builder.add_edge(START, "index_slice")
    builder.add_conditional_edges(
        "index_slice",
        route_question_nodes,
        {node_id: node_id for node_id in NODE_NAMES.values()},
    )

    for node_id in NODE_NAMES.values():
        builder.add_edge(node_id, "join_questions")

    builder.add_conditional_edges(
        "join_questions",
        route_after_questions,
        {
            "node_scenario": "node_scenario",
            "compile_material": "compile_material",
        },
    )
    builder.add_edge("node_scenario", "compile_material")
    builder.add_edge("compile_material", END)

    return builder.compile()


graph = build_question_graph()
