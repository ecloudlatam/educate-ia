"""Per-process provider circuits. State transitions never hold the lock across I/O."""

import logging
import os
from collections.abc import Callable, Iterator
from contextlib import contextmanager
from threading import Lock
from time import monotonic

import httpx
from fastapi import HTTPException

logger = logging.getLogger(__name__)


def transient_failure(error: BaseException) -> bool:
    # The Gemini SDK and LangChain may wrap transport and API errors.
    seen = set()
    while error is not None and id(error) not in seen:
        seen.add(id(error))
        if isinstance(error, (httpx.TransportError, TimeoutError, ConnectionError)):
            return True
        status = getattr(error, "status_code", None) or getattr(error, "code", None)
        if isinstance(error, httpx.HTTPStatusError):
            status = error.response.status_code
        if isinstance(status, int):
            return status in (408, 429) or 500 <= status < 600
        error = error.__cause__
    return False


class ProviderCircuit:
    def __init__(self, name: str, threshold: int, cooldown: int, clock: Callable[[], float] = monotonic):
        if threshold < 1 or cooldown < 1:
            raise ValueError("Circuit threshold and cooldown must be positive")
        self.name = name
        self.threshold = threshold
        self.cooldown = cooldown
        self.clock = clock
        self._lock = Lock()
        self._failures = 0
        self._retry_at: float | None = None
        self._probing = False
        self._epoch = 0

    @contextmanager
    def call(self) -> Iterator[None]:
        with self._lock:
            if self._retry_at is not None:
                if self._probing or self.clock() < self._retry_at:
                    raise HTTPException(503, f"{self.name} temporalmente no disponible")
                self._probing = True
                logger.info("provider=%s circuit=half_open", self.name)
            epoch = self._epoch

        try:
            yield
        except BaseException as exc:
            # A cancelled probe must also release its slot.
            self._finish(epoch, False, transient_failure(exc))
            raise
        else:
            self._finish(epoch, True, False)

    def _finish(self, epoch: int, success: bool, transient: bool) -> None:
        with self._lock:
            if epoch != self._epoch:
                return  # Late result from before the last opening.
            if success:
                if self._probing:
                    logger.info("provider=%s circuit=closed", self.name)
                self._failures = 0
                self._retry_at = None
            elif transient:
                self._failures += 1
                if self._probing or self._failures >= self.threshold:
                    self._retry_at = self.clock() + self.cooldown
                    self._epoch += 1
                    logger.warning("provider=%s circuit=open cooldown=%s", self.name, self.cooldown)
            self._probing = False


def configured(name: str) -> ProviderCircuit:
    prefix = name.upper()
    return ProviderCircuit(
        name,
        int(os.getenv(f"{prefix}_CIRCUIT_FAILURES", "5")),
        int(os.getenv(f"{prefix}_CIRCUIT_COOLDOWN", "60")),
    )


gemini = configured("Gemini")
elevenlabs = configured("ElevenLabs")
