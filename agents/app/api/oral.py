from typing import Any

from fastapi import APIRouter, Depends

from app.core.auth import authenticate
from app.domain.oral import Session
from app.infrastructure import elevenlabs

router = APIRouter(dependencies=[Depends(authenticate)])


@router.post("/provision")
async def provision() -> dict[str, Any]:
    return await elevenlabs.provision_agent()


@router.post("/session")
async def session(request: Session | None = None) -> dict[str, Any]:
    return await elevenlabs.create_session(request)


@router.get("/transcript/{conversation_id}")
async def transcript(conversation_id: str, binding: str) -> dict[str, Any]:
    return await elevenlabs.fetch_transcript(conversation_id, binding)
