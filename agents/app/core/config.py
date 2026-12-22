import os

from fastapi import HTTPException


def get_internal_api_token() -> str:
    return os.environ.get("INTERNAL_API_TOKEN", "")


def get_elevenlabs_api_key() -> str:
    key = os.environ.get("ELEVENLABS_API_KEY")
    if not key:
        raise HTTPException(503, "Configura ELEVENLABS_API_KEY en el servicio agents")
    return key


def get_elevenlabs_agent_id() -> str:
    value = os.getenv("ELEVENLABS_AGENT_ID")
    if not value:
        raise HTTPException(503, "Configura ELEVENLABS_AGENT_ID en agents")
    return value


def get_optional_elevenlabs_agent_id() -> str | None:
    return os.getenv("ELEVENLABS_AGENT_ID") or None


def get_gemini_api_key() -> str:
    api_key = os.getenv("GEMINI_API_KEY") or os.getenv("GOOGLE_API_KEY")
    if not api_key:
        raise RuntimeError("Configura GEMINI_API_KEY en el servicio agents para ejecutar LangGraph.")
    return api_key


def get_default_gemini_model() -> str:
    return os.getenv("GEMINI_MODEL") or "gemini-2.5-flash"


def get_langsmith_settings() -> dict[str, str | bool]:
    return {
        "langsmith_project": os.getenv("LANGSMITH_PROJECT") or "educate-ia",
        "langsmith_tracing": os.getenv("LANGSMITH_TRACING", "").lower() == "true"
        and bool(os.getenv("LANGSMITH_API_KEY")),
    }


def get_database_url() -> str | None:
    raw = (os.getenv("DATABASE_URL") or os.getenv("DB_URL") or "").strip()
    return raw or None


def get_typesafe_settings() -> dict[str, str | float | bool]:
    api_key = (os.getenv("TYPESAFE_API_KEY") or "").strip()
    raw_threshold = (os.getenv("TYPESAFE_CONFIDENCE_THRESHOLD") or "0.75").strip()
    try:
        threshold = max(0.0, min(1.0, float(raw_threshold)))
    except ValueError:
        threshold = 0.75
    return {
        "enabled": bool(api_key),
        "api_key": api_key,
        "confidence_threshold": threshold,
        "model": (os.getenv("TYPESAFE_MODEL") or "").strip(),
    }
