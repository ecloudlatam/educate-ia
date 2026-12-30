from typing import Any, Protocol

from app.domain.oral import Session


class Graph(Protocol):
    async def ainvoke(self, state: Any, *, config: dict) -> dict: ...
    async def aget_state(self, config: dict) -> Any: ...


class Voice(Protocol):
    async def provision_agent(self) -> dict: ...
    async def create_session(self, request: Session | None) -> dict: ...
    async def fetch_transcript(self, conversation_id: str, binding: str) -> dict: ...


async def read_thread(graph: Graph, thread_id: str) -> Any:
    return await graph.aget_state({"configurable": {"thread_id": thread_id}})
