"""In-memory frame buffers shared between threads."""

from __future__ import annotations

import threading
from collections import deque
from typing import Protocol

from .sources import Frame


class FrameSink(Protocol):
    """Receives every decoded frame of a camera (ring buffer, segment recorder)."""

    def push(self, frame: Frame) -> None: ...


class LatestQueue:
    """Bounded queue for the inference worker: when full the oldest frame is dropped (size 2)."""

    def __init__(self, maxsize: int = 2) -> None:
        self._items: deque[Frame] = deque(maxlen=maxsize)
        self._lock = threading.Lock()
        self.dropped = 0

    def put(self, frame: Frame) -> None:
        with self._lock:
            if self._items.maxlen is not None and len(self._items) == self._items.maxlen:
                self.dropped += 1
            self._items.append(frame)

    def get_nowait(self) -> Frame | None:
        with self._lock:
            return self._items.popleft() if self._items else None

    def __len__(self) -> int:
        with self._lock:
            return len(self._items)

    def clear(self) -> None:
        with self._lock:
            self._items.clear()


class FrameRing:
    """Ring buffer of the most recent frames of one camera, limited by age (`seconds`) and count.
    Used for snapshots and `test_camera`; video segments for clips live in clips.ring_buffer."""

    def __init__(self, seconds: float = 10.0, max_frames: int = 64) -> None:
        self._seconds = seconds
        self._frames: deque[Frame] = deque(maxlen=max_frames)
        self._lock = threading.Lock()

    def push(self, frame: Frame) -> None:
        with self._lock:
            self._frames.append(frame)
            while self._frames and frame.ts - self._frames[0].ts > self._seconds:
                self._frames.popleft()

    def latest(self) -> Frame | None:
        with self._lock:
            return self._frames[-1] if self._frames else None

    def between(self, t0: float, t1: float) -> list[Frame]:
        with self._lock:
            return [f for f in self._frames if t0 <= f.ts <= t1]

    def __len__(self) -> int:
        with self._lock:
            return len(self._frames)
