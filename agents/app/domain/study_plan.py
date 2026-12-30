from __future__ import annotations

import base64
import operator
from typing import Annotated, Any, Literal, TypedDict

from pydantic import BaseModel, Field, field_validator

METHODOLOGY_LABELS: dict[str, str] = {
    "erca": "ERCA (Experiencia, Reflexión, Conceptualización, Aplicación)",
}


class BookSectionInput(BaseModel):
    id: int
    title: str
    page_start: int = 1
    page_end: int = 1
    level: int = 1


class BookImageInput(BaseModel):
    id: int
    page_number: int = 1
    caption: str = ""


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
        "generate_document",
        "question",
    ] = Field(description="Intención principal del mensaje del docente.")
    document_kind: Literal["exam", "worksheet", "study_guide", "study_plan_doc"] | None = Field(
        default=None,
        description=(
            "Tipo de documento imprimible cuando intent=generate_document: "
            "'exam' (prueba/examen), 'worksheet' (taller/hoja de actividades), "
            "'study_guide' (guía de estudio) o 'study_plan_doc' (documento formal del plan ERCA)."
        ),
    )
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
    teacher_script: str = Field(
        default="",
        description=(
            "Guion textual completo y sencillo listo para que el docente lo lea o diga directamente en clase "
            "para explicar el tema con claridad y apropiarse del contenido."
        ),
    )
    teacher_explanation: str = Field(
        default="",
        description=(
            "Explicación conceptual clara y amena del tema central de esta fase para que el docente domine el contenido."
        ),
    )
    worked_example: str = Field(
        default="",
        description=(
            "Ejemplo real o ejercicio completamente resuelto paso a paso (todo masticado y listo para usar en pizarra "
            "o lectura guiada, ej. un amorfino completo analizado o una operación resuelta paso a paso) conectado con el hilo del tema."
        ),
    )
    development: str = Field(
        default="",
        description=(
            "Desarrollo de actividades paso a paso en clase para esta fase, redactado en español claro y formal, "
            "sin íconos ni referencias a números de página."
        ),
    )
    resources: str = Field(
        default="",
        description="Recursos didácticos o materiales necesarios para esta fase (ej. pizarra, texto base, tarjetas).",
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


class StudyDocumentTableRow(BaseModel):
    phase_or_label: str = Field(description="Columna 1: Fase ERCA con duración o bloque del plan (ej. 'Experiencia (15 min)').")
    objective: str = Field(description="Columna 2: Objetivo pedagógico concreto de esa fase o bloque.")
    content_and_explanation: str = Field(
        description=(
            "Columna 3: Guion listo para que el docente explique el tema con palabras sencillas y "
            "desarrollo paso a paso de la actividad en clase."
        )
    )
    resources_and_assessment: str = Field(
        default="",
        description=(
            "Columna 4: Ejemplo o ejercicio ya resuelto paso a paso (todo listo para clase), "
            "recursos didácticos y criterio de evaluación."
        ),
    )


class StudyDocumentSection(BaseModel):
    heading: str = Field(description="Encabezado claro de la sección del documento imprimible.")
    instructions: str = Field(
        default="",
        description="Consigna o indicación breve para el estudiante en esta sección.",
    )
    body: str = Field(
        default="",
        description="Texto explicativo, lectura o contexto de la sección (si aplica).",
    )
    items: list[str] = Field(
        default_factory=list,
        description="Preguntas, ejercicios o actividades numerables de esta sección.",
    )
    image_ids: list[int] = Field(
        default_factory=list,
        description="IDs numéricos exactos de figuras del catálogo disponible que ilustran esta sección (opcional).",
    )
    answer_key: list[str] = Field(
        default_factory=list,
        description="Respuestas esperadas o criterios de corrección para el docente (opcional).",
    )


class StudyDocumentOutput(BaseModel):
    document_kind: Literal["exam", "worksheet", "study_guide", "study_plan_doc"] = Field(
        default="study_plan_doc",
        description="Tipo de documento Word (.docx) generado.",
    )
    title: str = Field(description="Título formal del documento listo para Word (.docx).")
    subtitle: str = Field(default="", description="Subtítulo breve o tema específico.")
    subject_area: str = Field(description="Asignatura y núcleo temático.")
    estimated_duration: str = Field(default="45 minutos", description="Tiempo estimado de aplicación.")
    general_instructions: str = Field(
        description="Objetivo general o indicaciones claras al inicio del documento."
    )
    table_rows: list[StudyDocumentTableRow] = Field(
        default_factory=list,
        description=(
            "Filas de la matriz/cuadrícula estructurada (obligatorio con las 4 fases ERCA cuando "
            "document_kind='study_plan_doc'; opcional como tabla de especificaciones en talleres o pruebas)."
        ),
    )
    sections: list[StudyDocumentSection] = Field(
        default_factory=list,
        description="Secciones adicionales del documento (lecturas, actividades, preguntas o evaluación).",
    )
    teacher_notes: str = Field(
        default="",
        description="Criterios breves de evaluación o recomendaciones didácticas para el docente.",
    )
    assistant_message: str = Field(
        description=(
            "Mensaje breve en español confirmando que el documento Word (.docx) quedó listo para descargar "
            "y ofreciendo ajustarlo si el docente lo requiere."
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


class Passage(BaseModel):
    page: int = Field(ge=1)
    text: str = Field(min_length=1, max_length=1500)


class StudyPlanTurnRequest(BaseModel):
    retrieval: Literal["planning", "single", "multi", "history"] = "planning"
    chat_images: list[str] = Field(default_factory=list, max_length=4, repr=False)
    passages: list[Passage] = Field(default_factory=list, max_length=512, repr=False)

    @field_validator("chat_images")
    @classmethod
    def validate_images(cls, images):
        for image in images:
            if len(image) > 2796204:
                raise ValueError("Imagen demasiado grande")
            data = base64.b64decode(image, validate=True)
            if len(data) > 2097152 or not data.startswith(bytes.fromhex("ffd8ff")):
                raise ValueError("Imagen JPEG inválida")
        return images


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
    available_images: list[BookImageInput] = Field(default_factory=list)
    history: list[ChatTurnInput] = Field(default_factory=list)
    user_message: str
    resolved_scope: bool = False
    thread_id: str | None = Field(default=None, pattern=r"^[\w-]{1,128}$")
    model_name: str | None = None


class StudyPlanGraphState(TypedDict, total=False):
    retrieval: str
    review_passed: bool
    retry_keywords: str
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
    available_images: list[dict[str, Any]]
    history: list[dict[str, str]]
    user_message: str
    resolved_scope: bool
    model_name: str
    thread_id: str | None
    langsmith_run_id: str | None
    intent: str | None
    document_kind: str | None
    gate_decision: str | None
    gate_confidence: float | None
    intent_confidence: float | None
    gate_reason: str | None
    feedback: str
    action: Literal["reply", "fetch_scope"]
    assistant_message: str
    plan_json: dict[str, Any] | None
    plan_updated: bool
    generated_document: dict[str, Any] | None
    document_updated: bool
    traces: Annotated[list[dict[str, Any]], operator.add]
    consumption_logs: Annotated[list[dict[str, Any]], operator.add]
    total_tokens: int


class EvidenceReview(BaseModel):
    relevant: bool
    grounded: bool
    answers_question: bool
    pages: list[int]
    keywords: str = Field(description="Términos alternativos de búsqueda si la revisión falla.")
