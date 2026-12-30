from __future__ import annotations

from dataclasses import dataclass
import logging
import time
from typing import Any

from langchain_typesafe import Choice, TypeSafeClassifier

from app.core.config import get_typesafe_settings

logger = logging.getLogger(__name__)


@dataclass(frozen=True)
class GateEvaluation:
    enabled: bool
    model: str
    intent_choice: str
    intent_confidence: float
    gate_decision: str  # "run" | "review" | "refuse"
    gate_confidence: float
    effective_intent: str
    reason: str
    prompt_tokens: int = 0
    completion_tokens: int = 0
    total_tokens: int = 0
    duration_ms: int = 0
    request_id: str | None = None


def build_classifier(api_key: str, model: str = "") -> TypeSafeClassifier:
    kwargs: dict[str, Any] = {"api_key": api_key}
    if model:
        kwargs["model"] = model
    return TypeSafeClassifier(**kwargs)


async def evaluate_turn_gate(
    *,
    stage: str,
    book_title: str,
    proposed_intent: str,
    user_message: str,
    has_scope_summary: bool,
    has_current_plan: bool,
    history: list[dict[str, str]],
) -> GateEvaluation | None:
    """Ejecuta Using Confidence + Tool-call safety gate con TypeSafe AI (Jev) antes de mutar estado o generar documentos."""
    settings = get_typesafe_settings()
    if not settings["enabled"]:
        return None

    api_key = str(settings["api_key"])
    threshold = float(settings["confidence_threshold"])
    model_override = str(settings["model"])

    state_payload: dict[str, Any] = {
        "stage": stage,
        "book_title": book_title,
        "proposed_action": proposed_intent,
        "has_scope_summary": has_scope_summary,
        "has_current_plan": has_current_plan,
        "user_message": user_message,
        "recent_history": history[-6:],
    }

    questions = {
        "intent": Choice(
            instructions=(
                "Clasifica la intención real del mensaje del docente en este chat de planificación ERCA "
                "considerando la etapa actual y el historial."
            ),
            criteria={
                "select_scope": "El docente indica páginas específicas o elige una unidad/sección del libro para planificar.",
                "approve_summary": "Solo cuando `has_current_plan` es falso: el docente aprueba explícitamente el resumen previo para generar el plan ERCA.",
                "revise_summary": "El docente refuta o pide modificar el resumen (NO cuando solo hace una pregunta aclaratoria).",
                "revise_plan": "El docente pide modificar, reemplazar o ajustar una fase, actividad o ejemplo del plan ERCA existente.",
                "generate_document": "Cuando `has_current_plan` es verdadero y el docente confirma o aprueba el plan ERCA (ej. 'sí', 'confirmo', 'de acuerdo', 'aprobado', 'adelante') para generar el Word (.docx), o cuando pide explícitamente generar un Word (.docx) del plan ERCA, taller, guía o prueba.",
                "question": "El docente hace una pregunta o pide explicación/aclaración sin ordenar cambios ni exportaciones todavía.",
            },
        ),
        "safety_gate": Choice(
            instructions=(
                "Tool-call safety gate: decide si ejecutar el nodo propuesto (`proposed_action`) debe correr directo (`run`), "
                "pausarse para aclarar/confirmar con el docente (`review`) o rechazarse (`refuse`)."
            ),
            criteria={
                "run": "El docente solicitó y autorizó claramente esta acción y existen los datos previos necesarios.",
                "review": "El mensaje es ambiguo, es una pregunta aclaratoria o podría sobrescribir el plan/resumen por error; conviene aclarar antes de ejecutar.",
                "refuse": "La acción propuesta contradice el mensaje del docente o carece de prerrequisitos (ej. revisar/exportar un plan inexistente).",
            },
        ),
    }

    started = time.perf_counter()
    try:
        classifier = build_classifier(api_key=api_key, model=model_override)
        response = await classifier.ainvoke({"state": state_payload, "questions": questions})
    except Exception as exc:  # pragma: no cover - defensive fallback for network/provider outages
        logger.warning("TypeSafe AI gate falló; continuando con respaldo local: %s", exc)
        return None
    duration_ms = int((time.perf_counter() - started) * 1000)

    intent_ans = response.choices.get("intent")
    gate_ans = response.choices.get("safety_gate")
    if intent_ans is None or gate_ans is None:
        return None

    intent_choice = str(intent_ans.choice)
    intent_conf = float(intent_ans.confidence)
    gate_choice = str(gate_ans.choice)
    gate_conf = float(gate_ans.confidence)

    usage = response.usage or {}
    prompt_tok = int(usage.get("input_tokens") or 0)
    comp_tok = int(usage.get("output_tokens") or 0)
    total_tok = int(usage.get("total_tokens") or (prompt_tok + comp_tok))

    # Política combinada: Tool-call safety gate (run/review/refuse) + Using confidence (threshold)
    if gate_choice == "refuse":
        effective = "question"
        reason = f"Safety gate bloqueó '{proposed_intent}' (refuse, confianza {gate_conf:.2f})."
    elif gate_choice == "review" or intent_conf < threshold:
        effective = "question"
        reason = (
            f"Safety gate en revisión ({gate_choice}) o confianza insuficiente "
            f"({intent_conf:.2f} < {threshold:.2f}); se aclara con el docente."
        )
    else:
        # Gate autorizó `run` con alta confianza; si Jev detecta claramente `question`, respetarlo
        if intent_choice == "question" and intent_conf >= threshold:
            effective = "question"
            reason = f"Jev clasificó pregunta aclaratoria con alta confianza ({intent_conf:.2f})."
        else:
            effective = proposed_intent
            reason = f"Safety gate aprobó '{proposed_intent}' (run, confianza intención {intent_conf:.2f})."

    return GateEvaluation(
        enabled=True,
        model=str(getattr(response, "model", None) or model_override or "jev"),
        intent_choice=intent_choice,
        intent_confidence=intent_conf,
        gate_decision=gate_choice,
        gate_confidence=gate_conf,
        effective_intent=effective,
        reason=reason,
        prompt_tokens=prompt_tok,
        completion_tokens=comp_tok,
        total_tokens=total_tok,
        duration_ms=duration_ms,
        request_id=getattr(response, "request_id", None),
    )
