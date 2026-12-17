import hmac
import os

import httpx
from fastapi import Depends, FastAPI, Header, HTTPException

app = FastAPI(docs_url=None, redoc_url=None)


def authenticate(authorization: str = Header(default="")):
    token = os.environ.get("INTERNAL_API_TOKEN", "")
    if not token or not hmac.compare_digest(authorization, f"Bearer {token}"):
        raise HTTPException(401)


async def eleven(path: str, *, params: dict | None = None, payload: dict | None = None):
    key = os.environ.get("ELEVENLABS_API_KEY")
    if not key:
        raise HTTPException(503, "Configura ELEVENLABS_API_KEY en el servicio agents")
    try:
        async with httpx.AsyncClient(timeout=15) as client:
            response = await client.request(
                "POST" if payload is not None else "GET",
                f"https://api.elevenlabs.io/v1/{path}",
                params=params,
                json=payload,
                headers={"xi-api-key": key},
            )
            response.raise_for_status()
            return response.json()
    except httpx.HTTPStatusError as exc:
        if exc.response.status_code in (401, 403):
            raise HTTPException(424, "ElevenLabs rechazó la clave o sus permisos") from exc
        raise HTTPException(502, "ElevenLabs rechazó la solicitud") from exc
    except httpx.RequestError as exc:
        raise HTTPException(502, "ElevenLabs no está disponible") from exc


@app.post("/provision", dependencies=[Depends(authenticate)])
async def provision():
    configured_id = os.environ.get("ELEVENLABS_AGENT_ID")
    if configured_id:
        return {"agent_id": configured_id, "created": False}

    data = await eleven("convai/agents/create", payload={
        "name": "Educa IA - Evaluación oral",
        "conversation_config": {
            "agent": {
                "language": "es",
                "first_message": "Escucha la pregunta y responde cuando aparezca el contador.",
                "dynamic_variables": {"dynamic_variable_placeholders": {"oral_binding": ""}},
                "prompt": {
                    "prompt": (
                        "Eres el agente de una evaluación oral. Lee únicamente el primer mensaje "
                        "que contiene la pregunta autorizada por el docente. Después escucha la "
                        "respuesta hasta que el portal cierre el turno. Evita dar pistas, "
                        "corregir, calificar, reformular o hacer preguntas adicionales."
                    ),
                    "tool_ids": [],
                },
            },
        },
        "platform_settings": {
            "auth": {"enable_auth": True},
            "overrides": {
                "conversation_config_override": {"agent": {"first_message": True}},
            },
        },
    })
    if not isinstance(data.get("agent_id"), str) or not data["agent_id"]:
        raise HTTPException(502, "ElevenLabs no devolvió un ID de agente")
    return {"agent_id": data["agent_id"], "created": True}


def agent_id() -> str:
    value = os.environ.get("ELEVENLABS_AGENT_ID")
    if not value:
        raise HTTPException(503, "Configura ELEVENLABS_AGENT_ID en el servicio agents")
    return value


@app.post("/session", dependencies=[Depends(authenticate)])
async def session():
    return await eleven(
        "convai/conversation/get-signed-url",
        params={"agent_id": agent_id()},
    )


@app.get("/transcript/{conversation_id}", dependencies=[Depends(authenticate)])
async def transcript(conversation_id: str, binding: str):
    if not conversation_id.isascii() or not conversation_id.replace("_", "").replace("-", "").isalnum():
        raise HTTPException(422)
    configured_id = agent_id()
    data = await eleven(f"convai/conversations/{conversation_id}")
    if data.get("agent_id") != configured_id:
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
