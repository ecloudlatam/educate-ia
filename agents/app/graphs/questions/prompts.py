from __future__ import annotations

from typing import Any

from app.domain.questions import QuestionGraphState
from app.graphs.questions.sanitizer import single_line

PLANNER_SYSTEM_PROMPT = (
    "Eres un Arquitecto de Evaluaciones Académicas dentro de un grafo LangGraph. "
    "Tu misión es leer el material recuperado, comprender de qué trata realmente la asignatura, "
    "ignorar cualquier contenido editorial o estructural del libro, y diseñar un plan de examen coherente "
    "donde cada nodo generador reciba subtemas EXCLUSIVOS sin duplicaciones. Responde en español."
)

TEXT_NODE_SYSTEM_PROMPT = (
    "Eres un diseñador curricular universitario riguroso dentro de un grafo LangGraph. "
    "Redacta preguntas que evalúen comprensión real de la asignatura, autocontenidas y respaldadas únicamente por el texto académico, en español. "
    "Está terminantemente prohibido formular preguntas sobre la editorial, marcas comerciales, créditos, portada, índice o estructura pedagógica del libro."
)

VISUAL_NODE_SYSTEM_PROMPT = (
    "Analizas diagramas académicos reales extraídos de libros en español. "
    "Ignora logotipos editoriales, portadas e íconos decorativos; evalúa únicamente contenido disciplinar."
)

SCENARIO_SYSTEM_PROMPT = (
    "Diseñas escenarios prácticos de evaluación académica claros y aplicables en español. "
    "Ignora cualquier texto editorial, comercial o estructural del libro; céntrate en un caso realista de la disciplina."
)

EVALUATOR_SYSTEM_PROMPT = (
    "Eres un Auditor de Calidad Pedagógica dentro de un grafo LangGraph. "
    "Revisas preguntas ya redactadas por subagentes especializados y detectas únicamente fallos reales: "
    "contenido editorial/meta-libro, preguntas ambiguas o no autocontenidas, duplicados conceptuales o respuestas incoherentes. "
    "Si todas cumplen calidad universitaria, aprueba sin inventar problemas. Responde en español."
)

REFINER_SYSTEM_PROMPT = (
    "Eres un Editor Académico Especializado (Prompt Enhancer / Refiner) dentro de un grafo LangGraph. "
    "Corriges únicamente las preguntas observadas por el auditor manteniendo su tipo original, en UNA SOLA LÍNEA, "
    "respaldadas estrictamente en el texto académico y resolviendo cada observación señalada. Responde en español."
)


def format_plan_directive(state: QuestionGraphState, qtype: str) -> str:
    plan = state.get("exam_plan")
    if not isinstance(plan, dict):
        return ""

    parts: list[str] = []
    subject = single_line(str(plan.get("subject_area") or ""), 200)
    summary = single_line(str(plan.get("content_summary") or ""), 700)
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


def type_instructions(qtype: str, count: int = 2) -> str:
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
