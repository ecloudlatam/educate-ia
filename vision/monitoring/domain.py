from dataclasses import dataclass

SIMILARITY = 95


def accepts_liveness(status: str, confidence: float) -> bool:
    return status == "SUCCEEDED" and confidence >= 90


@dataclass(frozen=True)
class Detection:
    meta: tuple[str, str, float, bool]
    confidence: float
    bounds: list[float]
    center: list[float]


WORLD_CLASSES = {
    0: ("person", "Persona", 0.50, False),
    1: ("cell_phone", "Teléfono", 0.38, True),
    2: ("book", "Libro / apuntes", 0.50, True),
    3: ("laptop", "Laptop adicional", 0.58, True),
    4: ("cap", "Gorra", 0.48, True),
    5: ("cap", "Gorra / sombrero", 0.52, True),
    6: ("sunglasses", "Gafas oscuras", 0.48, True),
    7: ("headphones", "Auriculares", 0.48, True),
    8: ("headphones", "Auriculares", 0.45, True),
}

COCO_CLASSES = {
    0: ("person", "Persona", 0.55, False),
    67: ("cell_phone", "Teléfono", 0.40, True),
    73: ("book", "Libro / apuntes", 0.52, True),
    63: ("laptop", "Laptop adicional", 0.60, True),
}


def assess(boxes: list[Detection]) -> dict:
    people_centers = []
    detections = []
    prohibited = []
    for box in boxes:
        kind, label, min_conf, is_prohibited = box.meta
        conf = box.confidence
        if conf < min_conf:
            continue
        x1, y1, x2, y2 = box.bounds
        if kind == "person":
            people_centers.append(box.center)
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
