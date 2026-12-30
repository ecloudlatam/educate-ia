from dataclasses import dataclass
from typing import Protocol

from .domain import Detection, assess, accepts_liveness, SIMILARITY


class MissingRole(Exception):
    pass


class ProviderUnavailable(Exception):
    pass


class InvalidFrame(Exception):
    pass


class FrameTooLarge(Exception):
    pass


class Identity(Protocol):
    def session(self) -> dict: ...
    def liveness(self, session_id: str) -> dict: ...
    def matches(self, reference: bytes, picture: bytes, threshold: int) -> bool: ...


class Detector(Protocol):
    def detect(self, frame: bytes) -> list[Detection]: ...


@dataclass(frozen=True)
class Monitoring:
    identity: Identity
    detector: Detector

    def session(self) -> dict:
        return self.identity.session()

    def verify(self, session_id: str, reference: bytes) -> dict:
        result = self.identity.liveness(session_id)
        picture = result.get("ReferenceImage", {}).get("Bytes")
        if not picture or not accepts_liveness(result["Status"], result.get("Confidence", 0)):
            return {"verified": False}
        return {"verified": self.identity.matches(reference, picture, SIMILARITY)}

    def presence(self, frame: bytes) -> dict:
        if len(frame) > 512_000:
            raise FrameTooLarge
        return assess(self.detector.detect(frame))
