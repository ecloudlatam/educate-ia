from __future__ import annotations

import time
from typing import Any

from langchain_core.messages import HumanMessage, SystemMessage

from app.core.config import get_default_gemini_model
from app.domain.questions import (
    QUESTION_TYPE_LABELS,
    GeneratedImageBatch,
    QuestionGraphState,
)
from app.graphs.questions.prompts import VISUAL_NODE_SYSTEM_PROMPT, format_plan_directive
from app.graphs.questions.sanitizer import clean_and_sample_excerpt, single_line
from app.infrastructure import llm as llm_infra


async def node_image_choice(state: QuestionGraphState) -> dict[str, Any]:
    """Nodo visual multimodal: usa exclusivamente diagramas reales extraídos del PDF por LlamaParse."""
    label = QUESTION_TYPE_LABELS["image_choice"]
    images = list(state.get("images") or [])[:4]
    run_id = llm_infra.current_run_id() or state.get("langsmith_run_id")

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
    model_name = state.get("model_name") or get_default_gemini_model()
    excerpt, _ = clean_and_sample_excerpt(state.get("context_excerpt") or "", 18000)
    plan_block = format_plan_directive(state, "image_choice")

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

    system_text = VISUAL_NODE_SYSTEM_PROMPT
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
        llm = llm_infra.build_llm(model_name)
        structured = llm.with_structured_output(GeneratedImageBatch, include_raw=True)
        result = await llm_infra.invoke(
            structured,
            [SystemMessage(content=system_text), HumanMessage(content=human_content)]
        )
        duration_ms = int((time.perf_counter() - started) * 1000)
        raw_msg = result.get("raw")
        parsed: GeneratedImageBatch | None = result.get("parsed")
        prompt_tok, comp_tok, total_tok = llm_infra.extract_tokens(raw_msg)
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
        stem = single_line(entry.get("prompt_stem", ""), 320)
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
        explanation = single_line(entry.get("explanation", ""), 500)
        built_items.append(
            {
                "type": "image_choice",
                "type_label": label,
                "topic": f"Selección visual pág. {correct_meta['page_number']}",
                "page_ref": correct_meta["page_number"],
                "compiled_question": single_line(f"{stem} {' | '.join(inline_choices)}", 480),
                "compiled_answer": single_line(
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
