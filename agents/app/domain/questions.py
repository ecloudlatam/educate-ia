from __future__ import annotations

import operator
from typing import Annotated, Any, TypedDict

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


class QuestionIssue(BaseModel):
    item_index: int = Field(ge=0, description="Índice 0-based de la pregunta defectuosa en la lista.")
    reason: str = Field(description="Motivo concreto del defecto (editorial, ambigüedad, duplicado o respuesta incoherente).")
    fix_instruction: str = Field(description="Instrucción exacta para corregir el enunciado o la respuesta.")


class QualityEvaluation(BaseModel):
    approved: bool = Field(description="True si todas las preguntas cumplen los criterios pedagógicos.")
    overall_score: int = Field(default=100, ge=0, le=100, description="Puntaje global de calidad (0-100).")
    summary: str = Field(default="", description="Resumen breve del dictamen de calidad.")
    issues: list[QuestionIssue] = Field(
        default_factory=list,
        description="Lista de preguntas que requieren corrección; vacía si approved=True.",
    )


class RefinedQuestion(BaseModel):
    item_index: int = Field(ge=0, description="Índice 0-based original de la pregunta corregida.")
    compiled_question: str = Field(description="Enunciado corregido en UNA SOLA LÍNEA de máximo 440 caracteres.")
    compiled_answer: str = Field(description="Respuesta correcta y justificación breve en UNA SOLA LÍNEA.")
    options: list[str] = Field(default_factory=list, description="Opciones corregidas cuando aplique.")


class RefinedQuestionBatch(BaseModel):
    items: list[RefinedQuestion] = Field(default_factory=list)


class GraphImageInput(BaseModel):
    id: int
    page_number: int = 1
    filename: str
    mime_type: str = "image/png"
    data_base64: str


class QuestionGraphRequest(BaseModel):
    source_material_id: int
    source_title: str
    institution_id: int | None = None
    group_id: int | None = None
    user_id: int | None = None
    page_start: int = 1
    page_end: int = 1
    section_titles: list[str] = Field(default_factory=list)
    context_excerpt: str
    images: list[GraphImageInput] = Field(default_factory=list)
    question_types: list[str] = Field(default_factory=lambda: ["multiple_choice", "open_ended"])
    questions_per_type: int = Field(default=2, ge=1, le=10)
    questions_by_type: dict[str, int] = Field(default_factory=dict)
    create_scenario: bool = False
    model_name: str | None = None
    thread_id: str | None = Field(default=None, pattern=r"^[\w-]{1,128}$")
    enable_quality_loop: bool = True
    max_revisions: int = Field(default=1, ge=0, le=2)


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
    thread_id: str | None
    enable_quality_loop: bool
    max_revisions: int
    revision_round: int
    exam_plan: dict[str, Any] | None
    items: Annotated[list[dict[str, Any]], operator.add]
    working_items: list[dict[str, Any]]
    quality_report: dict[str, Any] | None
    flagged_issues: list[dict[str, Any]]
    traces: Annotated[list[dict[str, Any]], operator.add]
    consumption_logs: Annotated[list[dict[str, Any]], operator.add]
    scenario: dict[str, str] | None
    compiled_items: list[dict[str, Any]]
    compiled_body: str
    compiled_expected: str
    total_tokens: int
    langsmith_run_id: str | None
