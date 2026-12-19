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


class NodeAssignment(BaseModel):
    question_type: str = Field(
        description="Clave exacta del tipo de pregunta (multiple_choice, open_ended, true_false, fill_blank, matching, sequence, image_choice)."
    )
    focus_topics: list[str] = Field(
        default_factory=list,
        description="Subtemas conceptuales EXCLUSIVOS asignados a este nodo (sin solaparse con otros nodos).",
    )
    cognitive_level: str = Field(
        default="Comprensión y aplicación",
        description="Nivel cognitivo esperado (comprensión, aplicación, análisis o síntesis).",
    )
    target_pages: list[int] = Field(
        default_factory=list,
        description="Páginas de contenido académico real donde debe apoyarse este nodo.",
    )
    guidance: str = Field(
        default="",
        description="Guía breve para contextualizar las preguntas de modo que se entiendan por sí solas.",
    )


class ExamBlueprint(BaseModel):
    subject_area: str = Field(
        description="Asignatura y núcleo temático real identificado en el contenido evaluable."
    )
    content_summary: str = Field(
        description="Resumen claro (3-5 líneas) de qué trata realmente la materia en el fragmento, descartando preliminares editoriales."
    )
    excluded_editorial_notes: list[str] = Field(
        default_factory=list,
        description="Elementos editoriales, preliminares, índices o guías del libro descartados para no evaluarlos.",
    )
    learning_objectives: list[str] = Field(
        default_factory=list,
        description="Objetivos de aprendizaje concretos que medirá el examen.",
    )
    assignments: list[NodeAssignment] = Field(
        default_factory=list,
        description="Plan de subtemas exclusivos y páginas para cada tipo de pregunta solicitado.",
    )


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
    questions_by_type: dict[str, int]
    create_scenario: bool
    model_name: str
    exam_plan: dict[str, Any] | None
    items: Annotated[list[dict[str, Any]], operator.add]
    traces: Annotated[list[dict[str, Any]], operator.add]
    consumption_logs: Annotated[list[dict[str, Any]], operator.add]
    scenario: dict[str, str] | None
    compiled_items: list[dict[str, Any]]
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


_EDITORIAL_PATTERNS = [
    re.compile(r"\bISBN\b", re.IGNORECASE),
    re.compile(r"derechos\s+reservados", re.IGNORECASE),
    re.compile(r"prohibida\s+(?:la|su)\s+reproducci[óo]n", re.IGNORECASE),
    re.compile(r"portafolio\s+mentor", re.IGNORECASE),
    re.compile(r"maya\s+ediciones", re.IGNORECASE),
    re.compile(r"conoce\s+tu\s+libro", re.IGNORECASE),
    re.compile(r"c[óo]mo\s+(?:es|usar)\s+(?:este|tu)\s+libro", re.IGNORECASE),
    re.compile(r"p[áa]gina\s+de\s+entrada\s+de\s+bloque", re.IGNORECASE),
    re.compile(r"libros\s+de\s+texto\s+oficiales\s+con\s+respuestas", re.IGNORECASE),
    re.compile(r"soporte\s+t[ée]cnico\s+permanente\s+y\s+chatbot", re.IGNORECASE),
    re.compile(r"introducci[óo]n\s*/\s*preliminares", re.IGNORECASE),
]

_EDITORIAL_TITLE_RE = re.compile(
    r"^(?:introducci[óo]n\s*/\s*preliminares|preliminares|portada|contraportada|cr[ée]ditos?|"
    r"derechos\s+reservados|copyright|isbn\b|ficha\s+t[ée]cnica|equipo\s+editorial|"
    r"presentaci[óo]n(?:\s+editorial)?|pr[óo]logo|prefacio|[íi]ndice(?:\s+general|\s+de\s+contenidos?)?|"
    r"tabla\s+de\s+contenidos?|contenidos?|sumario|conoce\s+tu\s+libro|c[óo]mo\s+(?:es|usar)\s+(?:este|tu)\s+libro|"
    r"estructura\s+del\s+(?:libro|texto)|organizaci[óo]n\s+del\s+(?:libro|texto)|portafolio\s+mentor|"
    r"p[áa]gina\s+de\s+entrada\s+de\s+bloque|apertura\s+de\s+unidad|bibliograf[íi]a|referencias\s+bibliogr[áa]ficas)$",
    re.IGNORECASE,
)


def _is_editorial_block(block: str) -> bool:
    for pattern in _EDITORIAL_PATTERNS:
        if pattern.search(block):
            return True
    lines = [line.strip() for line in block.splitlines() if line.strip()]
    if len(lines) >= 5:
        toc_lines = sum(
            1
            for line in lines
            if re.search(
                r"(?:\.{3,}\s*\d{1,4}\s*$|^(?:unidad|cap[íi]tulo|bloque|m[óo]dulo|tema)\b.+\s+\d{1,4}\s*$)",
                line,
                re.IGNORECASE,
            )
        )
        if toc_lines >= 4 and (toc_lines / len(lines)) >= 0.4:
            return True
    return False


def _clean_and_sample_excerpt(raw_excerpt: str, max_chars: int = 52000) -> tuple[str, int]:
    """Descarta bloques editoriales/preliminares cuando existe contenido académico y muestrea equilibradamente."""
    text = (raw_excerpt or "").strip()
    if not text:
        return "", 0

    blocks = [b.strip() for b in re.split(r"(?=\[Página\s+\d+)", text) if b.strip()]
    removed = 0
    if len(blocks) > 1:
        kept = [b for b in blocks if not _is_editorial_block(b)]
        if kept:
            removed = len(blocks) - len(kept)
            blocks = kept

    joined = "\n\n".join(blocks)
    if len(joined) <= max_chars or len(blocks) <= 2:
        return joined[:max_chars], removed

    avg_len = max(400, max_chars // min(len(blocks), 24))
    target = max(4, max_chars // avg_len)
    step = max(1.0, len(blocks) / target)
    sampled: list[str] = []
    seen: set[int] = set()
    for i in range(target):
        idx = min(len(blocks) - 1, int(i * step))
        if idx in seen:
            continue
        seen.add(idx)
        sampled.append(blocks[idx])
    return "\n\n".join(sampled)[:max_chars], removed


def _format_plan_directive(state: QuestionGraphState, qtype: str) -> str:
    plan = state.get("exam_plan")
    if not isinstance(plan, dict):
        return ""

    parts: list[str] = []
    subject = _single_line(str(plan.get("subject_area") or ""), 200)
    summary = _single_line(str(plan.get("content_summary") or ""), 700)
    if subject or summary:
        parts.append(f"CONTEXTO DEL EXAMEN (Arquitecto): {subject}. {summary}".strip())

    objectives = [str(o).strip() for o in (plan.get("learning_objectives") or []) if str(o).strip()]
    if objectives:
        parts.append("Objetivos de aprendizaje: " + "; ".join(objectives[:5]))

    excluded = [str(e).strip() for e in (plan.get("excluded_editorial_notes") or []) if str(e).strip()]
    if excluded:
        parts.append("Contenido editorial DESCARTADO (prohibido preguntar sobre esto): " + "; ".join(excluded[:6]))

    my_assignment: dict[str, Any] | None = None
    other_topics: list[str] = []
    for entry in plan.get("assignments") or []:
        if not isinstance(entry, dict):
            continue
        if entry.get("question_type") == qtype:
            my_assignment = entry
        else:
            for topic in entry.get("focus_topics") or []:
                t = str(topic).strip()
                if t and t not in other_topics:
                    other_topics.append(t)

    if my_assignment:
        focus = [str(t).strip() for t in (my_assignment.get("focus_topics") or []) if str(t).strip()]
        pages = [str(p) for p in (my_assignment.get("target_pages") or []) if p]
        level = str(my_assignment.get("cognitive_level") or "").strip()
        guidance = str(my_assignment.get("guidance") or "").strip()
        if focus:
            parts.append("SUBTEMAS EXCLUSIVOS ASIGNADOS A ESTE NODO: " + " | ".join(focus))
        if level:
            parts.append(f"Nivel cognitivo requerido: {level}")
        if pages:
            parts.append("Páginas prioritarias de contenido real: " + ", ".join(pages))
        if guidance:
            parts.append(f"Guía de redacción contextualizada: {guidance}")

    if other_topics:
        parts.append(
            "TEMAS RESERVADOS PARA OTROS NODOS (NO repetir estos conceptos): "
            + " | ".join(other_topics[:18])
        )

    return "\n".join(parts)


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
    excerpt, removed_editorial = _clean_and_sample_excerpt(state.get("context_excerpt") or "", 52000)

    raw_sections = [str(s).strip() for s in (state.get("section_titles") or []) if str(s).strip()]
    academic_sections = [s for s in raw_sections if not _EDITORIAL_TITLE_RE.match(s)]
    section_titles = academic_sections or raw_sections

    images = list(state.get("images") or [])
    run_id = state.get("langsmith_run_id") or _current_run_id()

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
        "model_name": state.get("model_name") or os.getenv("GEMINI_MODEL") or "gemini-2.5-flash",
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
    model_name = state.get("model_name") or os.getenv("GEMINI_MODEL", "gemini-2.5-flash")
    source_title = state.get("source_title") or "Documento académico"
    page_start = int(state.get("page_start") or 1)
    page_end = int(state.get("page_end") or page_start)
    selected = list(state.get("question_types") or ["multiple_choice"])
    per_type = max(1, int(state.get("questions_per_type") or 2))
    by_type = state.get("questions_by_type") or {}
    sections = state.get("section_titles") or []
    excerpt, _ = _clean_and_sample_excerpt(state.get("context_excerpt") or "", 36000)
    run_id = _current_run_id() or state.get("langsmith_run_id")

    nodes_desc = "\n".join(
        f"- `{qtype}` ({QUESTION_TYPE_LABELS.get(qtype, qtype)}): {max(1, int(by_type.get(qtype, per_type)))} pregunta(s)"
        for qtype in selected
    )
    sections_line = ", ".join(sections[:12]) if sections else f"Páginas {page_start}–{page_end}"

    system_text = (
        "Eres un Arquitecto de Evaluaciones Académicas dentro de un grafo LangGraph. "
        "Tu misión es leer el material recuperado, comprender de qué trata realmente la asignatura, "
        "ignorar cualquier contenido editorial o estructural del libro, y diseñar un plan de examen coherente "
        "donde cada nodo generador reciba subtemas EXCLUSIVOS sin duplicaciones. Responde en español."
    )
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
        llm = _build_llm(model_name)
        structured = llm.with_structured_output(ExamBlueprint, include_raw=True)
        result = await structured.ainvoke(
            [SystemMessage(content=system_text), HumanMessage(content=user_prompt)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: ExamBlueprint | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = _extract_tokens(raw_msg)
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


def _type_instructions(qtype: str, count: int = 2) -> str:
    tf_balance = (
        " Como se solicitan 2 o más ítems, EQUILIBRA OBLIGATORIAMENTE las respuestas: incluye al menos una afirmación "
        "VERDADERA y al menos una FALSA (en las falsas altera un concepto sustancial real, nunca un truco trivial)."
        if count >= 2
        else ""
    )
    return {
        "multiple_choice": (
            "Genera preguntas de OPCIÓN MÚLTIPLE con 4 alternativas claras (A, B, C, D) incluidas dentro de "
            "`compiled_question` y una única respuesta correcta en `compiled_answer`. "
            "Los 3 distractores deben ser técnicamente plausibles y del mismo dominio conceptual (nunca obvios ni absurdos); "
            "evalúa comprensión, diferenciación o aplicación de un concepto real de la asignatura."
        ),
        "open_ended": (
            "Genera preguntas ABIERTAS analíticas, explicativas o de aplicación práctica que el estudiante pueda responder "
            "en 60 segundos demostrando comprensión real (por qué, cómo se relaciona o cómo se aplica un concepto), "
            "sin opciones ni verdadero/falso. En `compiled_answer` escribe una respuesta modelo concreta que diría el estudiante, no una rúbrica."
        ),
        "true_false": (
            "Genera afirmaciones conceptuales de VERDADERO O FALSO donde el participante indique si es Verdadero o Falso "
            "y justifique brevemente con fundamento del texto." + tf_balance
        ),
        "fill_blank": (
            "Genera enunciados de COMPLETAR usando '_____' únicamente en un término o concepto técnico central de la asignatura, "
            "con suficiente contexto disciplinar en la frase para deducirlo sin ambigüedad, e indica el término exacto en `compiled_answer`."
        ),
        "matching": (
            "Genera ejercicios de UNIR CON LÍNEA / RELACIONAR COLUMNAS con 3 pares numerados (1, 2, 3) y letras desordenadas (a, b, c) "
            "en una sola línea que relacionen CONCEPTOS, PROCESOS, AUTORES O FENÓMENOS DE LA ASIGNATURA con su definición, función o ejemplo "
            "(NUNCA secciones o bloques estructurales del libro)."
        ),
        "sequence": (
            "Genera ejercicios de SECUENCIA LÓGICA presentando 3 o 4 pasos desordenados con etiquetas [A], [B], [C]... "
            "que correspondan a un proceso, método, etapa histórica o procedimiento real de la materia "
            "(NUNCA el orden de capítulos o secciones del índice)."
        ),
    }.get(qtype, "Genera preguntas académicas conceptuales precisas basadas únicamente en el texto.")


async def _run_text_node(state: QuestionGraphState, qtype: str) -> dict[str, Any]:
    label = QUESTION_TYPE_LABELS[qtype]
    by_type = state.get("questions_by_type") or {}
    count = max(1, int(by_type.get(qtype) or state.get("questions_per_type") or 2))
    model_name = state.get("model_name") or os.getenv("GEMINI_MODEL", "gemini-2.5-flash")
    source_title = state.get("source_title") or "Documento académico"
    page_start = int(state.get("page_start") or 1)
    page_end = int(state.get("page_end") or page_start)
    excerpt = state.get("context_excerpt") or ""
    plan_block = _format_plan_directive(state, qtype)
    run_id = _current_run_id() or state.get("langsmith_run_id")

    system_text = (
        "Eres un diseñador curricular universitario riguroso dentro de un grafo LangGraph. "
        "Redacta preguntas que evalúen comprensión real de la asignatura, autocontenidas y respaldadas únicamente por el texto académico, en español. "
        "Está terminantemente prohibido formular preguntas sobre la editorial, marcas comerciales, créditos, portada, índice o estructura pedagógica del libro."
    )
    user_prompt = (
        f'Actúas como el nodo especializado "{label}".\n'
        f"Documento fuente: {source_title} (páginas {page_start} a {page_end}).\n\n"
        + (f"{plan_block}\n\n" if plan_block else "")
        + f"Instrucción del nodo:\n{_type_instructions(qtype, count)}\n"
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
    excerpt, _ = _clean_and_sample_excerpt(state.get("context_excerpt") or "", 18000)
    plan_block = _format_plan_directive(state, "image_choice")

    catalog_lines = [
        f"- {slot} (página {meta['page_number']}, archivo {meta['filename']})"
        for slot, meta in loaded.items()
    ]
    prompt_text = (
        f'Actúas como el nodo visual "{label}" en LangGraph.\n'
        + (f"{plan_block}\n\n" if plan_block else "")
        + "Figuras reales extraídas del PDF del libro:\n"
        + "\n".join(catalog_lines)
        + f"\n\nRedacta {count} pregunta(s) del tipo 'Seleccione la imagen correcta con una X' "
        "indicando cuál identificador exacto (`IMG_1`, `IMG_2`...) lleva la `[X]`.\n"
        "Reglas estrictas:\n"
        "1. DESCARTA portadas, logotipos de editorial, íconos decorativos, viñetas o banners de sección; "
        "prioriza únicamente diagramas, esquemas, gráficos, mapas o ilustraciones con contenido académico real.\n"
        "2. Formula consignas autocontenidas que evalúen comprensión conceptual ligada al tema de la asignatura.\n\n"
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

    system_text = (
        "Analizas diagramas académicos reales extraídos de libros en español. "
        "Ignora logotipos editoriales, portadas e íconos decorativos; evalúa únicamente contenido disciplinar."
    )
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
    excerpt, _ = _clean_and_sample_excerpt(state.get("context_excerpt") or "", 16000)
    plan = state.get("exam_plan") if isinstance(state.get("exam_plan"), dict) else {}
    plan_summary = _single_line(str(plan.get("content_summary") or ""), 600)
    plan_objectives = "; ".join(str(o).strip() for o in (plan.get("learning_objectives") or [])[:4] if str(o).strip())
    run_id = _current_run_id() or state.get("langsmith_run_id")

    system_text = (
        "Diseñas escenarios prácticos de evaluación académica claros y aplicables en español. "
        "Ignora cualquier texto editorial, comercial o estructural del libro; céntrate en un caso realista de la disciplina."
    )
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
    """Nodo final: deduplica, ordena las preguntas por tipo (máx. 30) y suma tokens totales."""
    order = list(QUESTION_TYPE_LABELS.keys())
    raw_items = list(state.get("items") or [])
    raw_items.sort(key=lambda item: order.index(item.get("type")) if item.get("type") in order else 99)

    deduped: list[dict[str, Any]] = []
    seen_stems: set[str] = set()
    for item in raw_items:
        stem_key = re.sub(r"[^a-z0-9áéíóúñ]+", " ", str(item.get("compiled_question") or "").lower()).strip()[:110]
        if stem_key and stem_key in seen_stems:
            continue
        if stem_key:
            seen_stems.add(stem_key)
        deduped.append(item)

    capped = deduped[:30]

    questions = [_single_line(item.get("compiled_question", ""), 490) for item in capped]
    answers = [_single_line(item.get("compiled_answer", "-"), 900) or "-" for item in capped]
    logs = list(state.get("consumption_logs") or [])
    total_tokens = sum(int(entry.get("total_tokens") or 0) for entry in logs)

    return {
        "compiled_items": capped,
        "compiled_body": "\n".join(questions),
        "compiled_expected": "\n".join(answers),
        "total_tokens": total_tokens,
    }


def build_question_graph():
    builder = StateGraph(QuestionGraphState)

    builder.add_node("index_slice", index_slice)
    builder.add_node("plan_exam", plan_exam)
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
    builder.add_edge("index_slice", "plan_exam")
    builder.add_conditional_edges(
        "plan_exam",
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
