"""Sliding-window smoothing of per-table samples (docs/04-cv-edge.md section 7)."""

from __future__ import annotations

import statistics
from collections import deque
from dataclasses import dataclass


@dataclass(frozen=True)
class RoiSample:
    ts: float
    people: int
    staff: int
    tableware: bool
    conf: float


@dataclass(frozen=True)
class SmoothedState:
    people_count: int
    staff_count: int
    tableware: bool
    confidence: float
    occurred_at: float  # middle of the window

    @property
    def key(self) -> tuple[int, int, bool]:
        return (self.people_count, self.staff_count, self.tableware)


class TableSmoother:
    """Keeps the samples of the last `window_sec` seconds (by frame time)."""

    def __init__(self, window_sec: float = 3.0) -> None:
        self.window_sec = window_sec
        self._samples: deque[RoiSample] = deque()

    def add(self, sample: RoiSample) -> None:
        if self._samples and sample.ts < self._samples[-1].ts:
            self._samples.clear()  # clock went backwards: start a new window
        self._samples.append(sample)
        while self._samples and sample.ts - self._samples[0].ts > self.window_sec:
            self._samples.popleft()

    def __len__(self) -> int:
        return len(self._samples)

    def state(self) -> SmoothedState | None:
        if not self._samples:
            return None
        samples = list(self._samples)
        # median_high/median_low always return an observed value: an even window split between
        # 0 and 2 people gives 2 (never a phantom 1); staff is rounded down as in the spec.
        people = statistics.median_high(s.people for s in samples)
        staff = statistics.median_low(s.staff for s in samples)
        tableware = sum(s.tableware for s in samples) * 2 >= len(samples)
        confidence = sum(s.conf for s in samples) / len(samples)
        return SmoothedState(
            people_count=people,
            staff_count=min(staff, people),
            tableware=tableware,
            confidence=round(confidence, 3),
            occurred_at=(samples[0].ts + samples[-1].ts) / 2.0,
        )
