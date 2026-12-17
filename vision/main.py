import hmac
import io
import os
from functools import lru_cache
from threading import Lock

import boto3
from botocore.exceptions import BotoCoreError, ClientError
from fastapi import Depends, FastAPI, File, Form, Header, HTTPException
from PIL import Image, UnidentifiedImageError

app = FastAPI(docs_url=None, redoc_url=None)
inference_lock = Lock()


def authenticate(authorization: str = Header(default="")):
    token = os.environ.get("INTERNAL_API_TOKEN", "")
    if not token or not hmac.compare_digest(authorization, f"Bearer {token}"):
        raise HTTPException(401)


def aws_client(service: str):
    return boto3.client(service, region_name=os.getenv("AWS_DEFAULT_REGION", "us-east-1"))


@app.post("/identity/session", dependencies=[Depends(authenticate)])
def session():
    role = os.environ.get("AWS_LIVENESS_ROLE_ARN")
    if not role:
        raise HTTPException(503, "Configura el rol de Face Liveness")
    try:
        credentials = aws_client("sts").assume_role(
            RoleArn=role, RoleSessionName="educa-liveness", DurationSeconds=900,
        )["Credentials"]
        session_id = aws_client("rekognition").create_face_liveness_session()["SessionId"]
    except (BotoCoreError, ClientError) as exc:
        raise HTTPException(502, "Face Liveness no está disponible") from exc
    return {
        "sessionId": session_id,
        "region": os.getenv("AWS_DEFAULT_REGION", "us-east-1"),
        "credentials": {
            "accessKeyId": credentials["AccessKeyId"],
            "secretAccessKey": credentials["SecretAccessKey"],
            "sessionToken": credentials["SessionToken"],
            "expiration": credentials["Expiration"].isoformat(),
        },
    }


@app.post("/identity/verify", dependencies=[Depends(authenticate)])
def verify(session_id: str = Form(), reference: bytes = File()):
    try:
        client = aws_client("rekognition")
        result = client.get_face_liveness_session_results(SessionId=session_id)
        picture = result.get("ReferenceImage", {}).get("Bytes")
        if result["Status"] != "SUCCEEDED" or result.get("Confidence", 0) < 90 or not picture:
            return {"verified": False}
        matches = client.compare_faces(
            SourceImage={"Bytes": reference},
            TargetImage={"Bytes": picture},
            SimilarityThreshold=95,
        )["FaceMatches"]
        return {"verified": bool(matches)}
    except (BotoCoreError, ClientError) as exc:
        raise HTTPException(502, "Rekognition no pudo verificar la identidad") from exc


@lru_cache(maxsize=1)
def detector():
    from ultralytics import YOLO

    return YOLO(os.getenv("YOLO_WEIGHTS", "yolo11n.pt"))


TRACKED_CLASSES = {
    0: ("person", "Persona", 0.55, False),
    67: ("cell_phone", "Teléfono", 0.40, True),
    73: ("book", "Libro / apuntes", 0.52, True),
    63: ("laptop", "Laptop adicional", 0.60, True),
}


@app.post("/presence", dependencies=[Depends(authenticate)])
def presence(frame: bytes = File()):
    if len(frame) > 512_000:
        raise HTTPException(413)
    try:
        image = Image.open(io.BytesIO(frame), formats=["JPEG"])
        if image.width > 1280 or image.height > 1280:
            raise HTTPException(422)
        image = image.convert("RGB")
    except (UnidentifiedImageError, OSError, Image.DecompressionBombError) as exc:
        raise HTTPException(422) from exc
    with inference_lock:
        result = detector().predict(
            image,
            classes=list(TRACKED_CLASSES.keys()),
            conf=0.38,
            imgsz=416,
            verbose=False,
        )[0]
    people_centers = []
    detections = []
    prohibited = []
    for box in result.boxes:
        cls_id = int(box.cls[0])
        meta = TRACKED_CLASSES.get(cls_id)
        if not meta:
            continue
        kind, label, min_conf, is_prohibited = meta
        conf = float(box.conf[0])
        if conf < min_conf:
            continue
        x1, y1, x2, y2 = box.xyxyn[0].tolist()
        if cls_id == 0:
            people_centers.append(box.xywhn[0, :2].tolist())
        if is_prohibited and kind not in prohibited:
            prohibited.append(kind)
        detections.append({
            "kind": kind,
            "label": label,
            "confidence": round(conf, 2),
            "box": [round(x1, 4), round(y1, 4), round(x2, 4), round(y2, 4)],
            "prohibited": is_prohibited,
        })
    count = len(people_centers)
    center = people_centers[0] if count == 1 else None
    return {
        "people": count,
        "center": center,
        "prohibited": prohibited,
        "detections": detections,
    }
