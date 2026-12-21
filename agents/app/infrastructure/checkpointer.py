from __future__ import annotations

from collections.abc import AsyncIterator, Callable
from contextlib import asynccontextmanager
from typing import Any

from langgraph.checkpoint.memory import MemorySaver

from app.core.config import get_database_url

_fallback_memory = MemorySaver()
_active_checkpointer: Any = _fallback_memory
_backend_name: str = "memory"
_listeners: list[Callable[[Any], None]] = []


def get_checkpointer() -> Any:
    return _active_checkpointer


def get_checkpointer_backend() -> str:
    return _backend_name


def register_checkpointer_listener(callback: Callable[[Any], None]) -> None:
    _listeners.append(callback)
    callback(_active_checkpointer)


def _notify(checkpointer: Any, backend: str) -> None:
    global _active_checkpointer, _backend_name
    _active_checkpointer = checkpointer
    _backend_name = backend
    for callback in _listeners:
        callback(checkpointer)


@asynccontextmanager
async def lifespan_checkpointer() -> AsyncIterator[Any]:
    db_url = get_database_url()
    if not db_url:
        print("LangGraph checkpointer: MemorySaver (sin DATABASE_URL)", flush=True)
        _notify(_fallback_memory, "memory")
        yield _fallback_memory
        return

    from langgraph.checkpoint.postgres.aio import AsyncPostgresSaver
    from psycopg.rows import dict_row
    from psycopg_pool import AsyncConnectionPool

    pool = AsyncConnectionPool(
        conninfo=db_url,
        max_size=10,
        open=False,
        kwargs={
            "autocommit": True,
            "prepare_threshold": 0,
            "row_factory": dict_row,
        },
    )
    await pool.open()
    try:
        saver = AsyncPostgresSaver(pool)
        await saver.setup()
        print("LangGraph checkpointer: AsyncPostgresSaver conectado a PostgreSQL", flush=True)
        _notify(saver, "postgres")
        yield saver
    finally:
        _notify(_fallback_memory, "memory")
        await pool.close()
