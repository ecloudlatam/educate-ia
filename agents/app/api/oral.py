from typing import Any

from fastapi import APIRouter, Depends

from app.core.auth import authenticate
from app.domain.oral import Session
from app.wiring import oral

router = APIRouter(dependencies=[Depends(authenticate)])


@router.post("/provision")
async def provision() -> dict[str, Any]:
    return await oral.provision()


@router.post("/session")
async def session(request: Session | None = None) -> dict[str, Any]:
    return await oral.session(request)


@router.get("/transcript/{conversation_id}")
async def transcript(conversation_id: str, binding: str) -> dict[str, Any]:
    return await oral.transcript(conversation_id, binding)
