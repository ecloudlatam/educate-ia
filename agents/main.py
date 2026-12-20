"""Punto de entrada ASGI para uvicorn/Railway (`uvicorn main:app`)."""

from app.main import app

__all__ = ["app"]
