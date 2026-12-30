from __future__ import annotations

import asyncio
from typing import Any

from langchain_google_genai import ChatGoogleGenerativeAI
from langsmith.run_helpers import get_current_run_tree

from app.infrastructure import circuits
from app.core.config import get_default_gemini_model, get_gemini_api_key


def current_run_id() -> str | None:
    try:
        tree = get_current_run_tree()
        if tree and getattr(tree, "id", None):
            return str(tree.id)
    except Exception:
        return None
    return None


def build_llm(model_name: str | None = None) -> ChatGoogleGenerativeAI:
    api_key = get_gemini_api_key()
    resolved_model = model_name or get_default_gemini_model()
    return ChatGoogleGenerativeAI(
        model=resolved_model,
        google_api_key=api_key,
        temperature=0.25,
        max_retries=1,
    )


def extract_tokens(raw_msg: Any) -> tuple[int, int, int]:
    usage = getattr(raw_msg, "usage_metadata", None) or {}
    if isinstance(usage, dict):
        prompt_tok = int(usage.get("input_tokens", 0) or 0)
        comp_tok = int(usage.get("output_tokens", 0) or 0)
        total_tok = int(usage.get("total_tokens", 0) or (prompt_tok + comp_tok))
        return prompt_tok, comp_tok, total_tok
    return 0, 0, 0


async def invoke(model: Any, messages: Any) -> Any:
    with circuits.gemini.call():
        async with asyncio.timeout(120):
            return await model.ainvoke(messages)
