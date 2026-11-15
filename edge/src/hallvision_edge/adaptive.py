"""Adaptive FPS (docs/04-cv-edge.md section 11).

If the average inference latency exceeds 80 % of the frame interval, the effective FPS of the
cameras is lowered by 1 (minimum 1); after 60 s below 50 % it is raised back by 1 (up to
`fps_target`). The sum of all effective FPS never exceeds `HV_MAX_PROCESS_FPS_TOTAL`.

The "frame interval" is the time budget of one inference call: 1 / (sum of the effective FPS of
all cameras), because one detector serves every camera round-robin.
"""

from __future__ import annotations

import threading
from collections import deque
from collections.abc import Callable, Mapping

import structlog

from .clock import Clock, SystemClock

log = structlog.get_logger(__name__)

HIGH = 0.80
LOW = 0.50
RAISE_AFTER_SEC = 60.0
WINDOW_SEC = 10.0
MIN_SAMPLES = 3


def budget_caps(targets: Mapping[int, int], total_budget: int) -> dict[int, int]:
    """Per-camera ceilings so that their sum fits `total_budget`: the busiest camera is lowered
    first, nobody goes below 1 fps."""
    caps = {cam: max(1, int(t)) for cam, t in targets.items()}
    while sum(caps.values()) > total_budget:
        cam = max(caps, key=lambda c: (caps[c], c))
        if caps[cam] <= 1:
            break  # more cameras than the budget: every camera still gets 1 fps
        caps[cam] -= 1
    return caps


class AdaptiveFps:
    """Feed it `observe(seconds)` after each inference and call `evaluate()` every few seconds;
    `apply(camera_id, fps)` is invoked when a camera's effective FPS changes."""

    def __init__(
        self,
        apply: Callable[[int, int], None],
        total_budget: int = 24,
        clock: Clock | None = None,
    ) -> None:
        self._apply = apply
        self.total_budget = total_budget
        self._clock = clock or SystemClock()
        self._lock = threading.Lock()
        self._samples: deque[tuple[float, float]] = deque()  # (monotonic time, seconds)
        self._targets: dict[int, int] = {}
        self._caps: dict[int, int] = {}
        self.current: dict[int, int] = {}
        self._calm_since: float | None = None

    def set_cameras(self, targets: Mapping[int, int]) -> None:
        """New configuration: effective FPS restart from the configured targets (within budget)."""
        with self._lock:
            self._targets = {c: max(1, int(t)) for c, t in targets.items()}
            self._caps = budget_caps(self._targets, self.total_budget)
            previous = self.current
            self.current = {c: min(previous.get(c, cap), cap) for c, cap in self._caps.items()}
            effective = dict(self.current)
            self._calm_since = None
        for cam, fps in effective.items():
            self._apply(cam, fps)

    def observe(self, seconds: float) -> None:
        now = self._clock.monotonic()
        with self._lock:
            self._samples.append((now, seconds))
            while self._samples and now - self._samples[0][0] > WINDOW_SEC:
                self._samples.popleft()

    def average_latency(self) -> float | None:
        now = self._clock.monotonic()
        with self._lock:
            recent = [s for t, s in self._samples if now - t <= WINDOW_SEC]
        return sum(recent) / len(recent) if len(recent) >= MIN_SAMPLES else None

    def evaluate(self) -> bool:
        """Returns True if the effective FPS of some camera changed."""
        avg = self.average_latency()
        now = self._clock.monotonic()
        with self._lock:
            total = sum(self.current.values())
            if avg is None or total == 0:
                return False
            interval = 1.0 / total
            changes: dict[int, int] = {}
            if avg > HIGH * interval:
                self._calm_since = None
                changes = {c: f - 1 for c, f in self.current.items() if f > 1}
                self._samples.clear()  # judge the new rate on fresh measurements
            elif avg < LOW * interval:
                if self._calm_since is None:
                    self._calm_since = now
                elif now - self._calm_since >= RAISE_AFTER_SEC:
                    changes = {
                        c: f + 1 for c, f in self.current.items() if f < self._caps.get(c, f)
                    }
                    self._calm_since = now
                    self._samples.clear()
            else:
                self._calm_since = None
            self.current.update(changes)
        for cam, fps in changes.items():
            log.info("fps_adapted", camera_id=cam, fps=fps, avg_latency_ms=int(avg * 1000))
            self._apply(cam, fps)
        return bool(changes)
