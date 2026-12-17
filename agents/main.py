import hmac
import os

import httpx
from fastapi import Depends, FastAPI, Header, HTTPException

app = FastAPI(docs_url=None, redoc_url=None)


def authenticate(authorization: str = Header(default="")):
    token = os.environ.get("INTERNAL_API_TOKEN", "")
    if not token or not hmac.compare_digest(authorization, f"Bearer {token}"):
        raise HTTPException(401)


async def eleven(path: str, params: dict | None = None):
    key = os.environ.get("ELEVENLABS_API_KEY")
    if not key or not os.environ.get("ELEVENLABS_AGENT_ID"):
        raise HTTPException(503, "Configura ElevenLabs")
    try:
        async with httpx.AsyncClient(timeout=15) as client:
            response = await client.get(
                f"https://api.elevenlabs.io/v1/{path}",
                params=params,
                headers={"xi-api-key": key},
            )
            response.raise_for_status()
            return response.json()
    except httpx.HTTPError as exc:
        raise HTTPException(502, "ElevenLabs no está disponible") from exc


@app.post("/session", dependencies=[Depends(authenticate)])
async def session():
    return await eleven(
        "convai/conversation/get-signed-url",
        {"agent_id": os.environ.get("ELEVENLABS_AGENT_ID")},
    )


@app.get("/transcript/{conversation_id}", dependencies=[Depends(authenticate)])
async def transcript(conversation_id: str, binding: str):
    if not conversation_id.isascii() or not conversation_id.replace("_", "").replace("-", "").isalnum():
        raise HTTPException(422)
    data = await eleven(f"convai/conversations/{conversation_id}")
    if data.get("agent_id") != os.environ.get("ELEVENLABS_AGENT_ID"):
        raise HTTPException(404)
    if data.get("status") != "done":
        return {"text": None}
    variables = (data.get("conversation_initiation_client_data") or {}).get("dynamic_variables") or {}
    if not hmac.compare_digest(str(variables.get("oral_binding", "")), binding):
        raise HTTPException(404)
    return {"text": "\n".join(
        item["message"] for item in data.get("transcript", [])
        if item.get("role") == "user" and item.get("message")
    )}
