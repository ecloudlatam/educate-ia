import io
import os
from functools import lru_cache
from pathlib import Path
from threading import Lock

from PIL import Image, UnidentifiedImageError

from .application import InvalidFrame
from .domain import WORLD_CLASSES, COCO_CLASSES, Detection

inference_lock = Lock()


@lru_cache(maxsize=1)
def detector():
    from ultralytics import YOLO

    configured = os.getenv("YOLO_WEIGHTS")
    if configured:
        weights_path = configured
        is_world = "world" in Path(configured).name.lower()
    elif Path("proctoring-world.pt").exists():
        weights_path = "proctoring-world.pt"
        is_world = True
    else:
        weights_path = "yolo11n.pt"
        is_world = False
    return YOLO(weights_path), (WORLD_CLASSES if is_world else COCO_CLASSES)


class YoloDetector:
    def detect(self, frame: bytes) -> list[Detection]:
        try:
            image = Image.open(io.BytesIO(frame), formats=["JPEG"])
            if image.width > 1280 or image.height > 1280:
                raise InvalidFrame
            image = image.convert("RGB")
        except (UnidentifiedImageError, OSError, Image.DecompressionBombError) as exc:
            raise InvalidFrame from exc
        model, tracked_classes = detector()
        with inference_lock:
            result = model.predict(
                image,
                classes=list(tracked_classes.keys()),
                conf=0.38,
                imgsz=416,
                verbose=False,
            )[0]
        return [
            Detection(tracked_classes[int(box.cls[0])], float(box.conf[0]),
                      box.xyxyn[0].tolist(), box.xywhn[0, :2].tolist())
            for box in result.boxes if int(box.cls[0]) in tracked_classes
        ]
