from __future__ import annotations

import operator
from typing import Annotated, Any, Literal, TypedDict

from pydantic import BaseModel, Field

METHODOLOGY_LABELS: dict[str, str] = {
    "erca": "ERCA (Experiencia, Reflexión, Conceptualización, Aplicación)",
}


class BookSectionInput(BaseModel):
    id: int
    title: str
    page_start: int = 1
    page_end: int = 1
    level: int = 1


class ChatTurnInput(BaseModel):
    role: Literal["user", "assistant", "system"]
    content: str


class BookOverviewOutput(BaseModel):
    subject_area: str = Field(description="Asignatura y tema principal real del libro.")
    description: str = Field(description="Descripción clara (3-5 líneas) de qué trata el libro.")
    welcome_message: str = Field(
        description=(
            "Mensaje conversacional en español presentando de qué trata el libro, "
            "mencionando brevemente sus unidades o bloques principales y preguntando "
            "de qué página a qué página o qué unidad desea planificar."
        )
    )


class TurnIntentOutput(BaseModel):
    intent: Literal[
        "select_scope",
        "approve_summary",
        "revise_summary",
        "revise_plan",
        "question",
    ] = Field(description="Intención principal del mensaje del docente.")
    page_start: int | None = Field(
        default=None,
        description="Página inicial solicitada si intent=select_scope (o null si eligió por unidad).",
    )
    page_end: int | None = Field(
        default=None,
        description="Página final solicitada si intent=select_scope (o null si eligió por unidad).",
    )
    section_ids: list[int] = Field(
        default_factory=list,
        description="IDs exactos de secciones/unidades del catálogo si el docente nombró una unidad o capítulo.",
    )
    feedback: str = Field(
        default="",
        description="Instrucciones o refutación concreta del docente para ajustar resumen o plan.",
    )
    reply: str = Field(
        default="",
        description="Respuesta conversacional directa solo cuando intent=question o falta aclarar páginas.",
    )


class ScopeSummaryOutput(BaseModel):
    scope_label: str = Field(description="Etiqueta clara del tramo seleccionado (ej. 'Unidad 2 · Págs. 14–28').")
    key_topics: list[str] = Field(default_factory=list, description="Temas clave identificados en el tramo.")
    summary_text: str = Field(
        description="Resumen pedagógico claro y fiel al contenido del tramo seleccionado."
    )
    assistant_message: str = Field(
        description=(
            "Mensaje conversacional presentando el resumen del tramo seleccionado y preguntando "
            "explícitamente al docente si le parece bien para generar la planificación o si desea refutar o ajustar algo."
        )
    )


class ErcaPhase(BaseModel):
    phase: Literal["Experiencia", "Reflexión", "Conceptualización", "Aplicación"]
    objective: str = Field(description="Objetivo concreto de esta fase en una oración clara, sin viñetas ni íconos.")
    duration_minutes: int = Field(default=15, ge=5, le=180)
    development: str = Field(
        default="",
        description=(
            "Desarrollo metodológico de la fase redactado como un párrafo escrito formal y fluido, "
            "sin viñetas, sin guiones, sin íconos y sin mencionar números de página ni origen del texto."
        ),
    )
    activities: list[str] = Field(default_factory=list, description="Opcional; dejar vacío cuando se redacta en prosa.")


class ErcaStudyPlanOutput(BaseModel):
    title: str = Field(description="Título claro y formal del plan de estudio, sin íconos ni números de página.")
    methodology: str = Field(default="ERCA", description="Metodología aplicada (ERCA).")
    subject_area: str = Field(description="Asignatura y núcleo temático.")
    estimated_duration: str = Field(description="Duración total estimada (ej. '90 minutos').")
    learning_objectives: str = Field(
        description="Objetivos de aprendizaje redactados en un párrafo claro, sin viñetas ni íconos."
    )
    phases: list[ErcaPhase] = Field(
        description="Exactamente las 4 fases ERCA en orden: Experiencia, Reflexión, Conceptualización y Aplicación."
    )
    assessment_strategy: str = Field(
        description="Evaluación del aprendizaje redactada en un párrafo claro, sin viñetas, sin íconos ni referencias a páginas."
    )
    assistant_message: str = Field(
        description=(
            "Nota breve de cierre (1 oración) invitando al docente a revisar la planificación y "
            "pedir ajustes si lo desea, sin íconos ni viñetas."
        )
    )


class StudyPlanOverviewRequest(BaseModel):
    material_id: int
    book_title: str
    methodology: str = "erca"
    page_count: int = 1
    sections: list[BookSectionInput] = Field(default_factory=list)
    sample_excerpt: str = ""
    thread_id: str | None = Field(default=None, pattern=r"^[\w-]{1,128}$")
    model_name: str | None = None


class StudyPlanTurnRequest(BaseModel):
    material_id: int
    book_title: str
    methodology: str = "erca"
    stage: Literal["awaiting_scope", "awaiting_summary_approval", "plan_generated"] = "awaiting_scope"
    page_count: int = 1
    sections: list[BookSectionInput] = Field(default_factory=list)
    page_start: int | None = None
    page_end: int | None = None
    section_ids: list[int] = Field(default_factory=list)
    book_summary: str = ""
    scope_summary: str = ""
    slice_excerpt: str = ""
    current_plan: dict[str, Any] | None = None
    history: list[ChatTurnInput] = Field(default_factory=list)
    user_message: str
    resolved_scope: bool = False
    thread_id: str | None = Field(default=None, pattern=r"^[\w-]{1,128}$")
    model_name: str | None = None


class StudyPlanGraphState(TypedDict, total=False):
    mode: Literal["overview", "turn"]
    material_id: int
    book_title: str
    methodology: str
    stage: str
    page_count: int
    sections: list[dict[str, Any]]
    sample_excerpt: str
    page_start: int | None
    page_end: int | None
    section_ids: list[int]
    book_summary: str
    scope_summary: str
    slice_excerpt: str
    current_plan: dict[str, Any] | None
    history: list[dict[str, str]]
    user_message: str
    resolved_scope: bool
    model_name: str
    thread_id: str | None
    langsmith_run_id: str | None
    intent: str | None
    feedback: str
    action: Literal["reply", "fetch_scope"]
    assistant_message: str
    plan_json: dict[str, Any] | None
    plan_updated: bool
    traces: Annotated[list[dict[str, Any]], operator.add]
    consumption_logs: Annotated[list[dict[str, Any]], operator.add]
    total_tokens: int
