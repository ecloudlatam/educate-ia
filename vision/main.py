import hmac
import os

from fastapi import Depends, FastAPI, File, Form, Header, HTTPException

from monitoring.application import FrameTooLarge, InvalidFrame, MissingRole, Monitoring, ProviderUnavailable
from monitoring.aws import AwsIdentity
from monitoring.yolo import YoloDetector

app = FastAPI(docs_url=None, redoc_url=None)
monitor = Monitoring(AwsIdentity(), YoloDetector())


def authenticate(authorization: str = Header(default="")):
    token = os.environ.get("INTERNAL_API_TOKEN", "")
    if not token or not hmac.compare_digest(authorization, f"Bearer {token}"):
        raise HTTPException(401)


@app.post("/identity/session", dependencies=[Depends(authenticate)])
def session():
    try:
        return monitor.session()
    except MissingRole as exc:
        raise HTTPException(503, str(exc)) from exc
    except ProviderUnavailable as exc:
        raise HTTPException(502, str(exc)) from exc


@app.post("/identity/verify", dependencies=[Depends(authenticate)])
def verify(session_id: str = Form(), reference: bytes = File()):
    try:
        return monitor.verify(session_id, reference)
    except ProviderUnavailable as exc:
        raise HTTPException(502, str(exc)) from exc


@app.post("/presence", dependencies=[Depends(authenticate)])
def presence(frame: bytes = File()):
    try:
        return monitor.presence(frame)
    except FrameTooLarge as exc:
        raise HTTPException(413) from exc
    except InvalidFrame as exc:
        raise HTTPException(422) from exc
