"""Build custom YOLO-World weights with embedded proctoring class prompts.

Run at Docker image build time so text embeddings are baked into the .pt file
and runtime inference needs no CLIP downloads or extra memory.
"""

from pathlib import Path

from ultralytics import YOLOWorld

PROCTORING_PROMPTS = [
    "person",
    "cell phone",
    "book",
    "laptop",
    "baseball cap",
    "hat",
    "sunglasses",
    "headphones",
    "earbuds",
]


def main() -> None:
    base_weights = Path("yolov8s-worldv2.pt")
    output_weights = Path("proctoring-world.pt")

    model = YOLOWorld(str(base_weights))
    model.set_classes(PROCTORING_PROMPTS)
    model.save(str(output_weights))

    if base_weights.exists():
        base_weights.unlink()


if __name__ == "__main__":
    main()
