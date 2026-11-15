"""CaptureWorker: one thread per camera (docs/04-cv-edge.md section 3)."""

from __future__ import annotations

import threading
from collections import deque
from collections.abc import Callable, Sequence
from dataclasses import dataclass

import structlog

from ..clock import Clock, SystemClock
from .buffers import FrameSink, LatestQueue
from .sources import Frame, FrameSource, SourceError

log = structlog.get_logger(__name__)

RECONNECT_BACKOFF: tuple[int, ...] = (1, 2, 4, 8, 15, 30)
STALE_AFTER_SEC = 10.0


@dataclass(frozen=True)
class CameraStats:
    id: int
    status: str  # unknown | online | offline | degraded (heartbeat enum)
    fps: float
    last_frame_at: float | None
    latency_ms: int | None


class CaptureWorker(threading.Thread):
    """Reads frames, keeps the newest one at `fps_target` (extra frames are skipped), reconnects
    with backoff 1,2,4,8,15,30 s, feeds the inference queue and the frame sinks (ring buffers)."""

    def __init__(
        self,
        camera_id: int,
        source_factory: Callable[[], FrameSource],
        fps_target: int,
        queue: LatestQueue | None = None,
        sinks: Sequence[FrameSink] = (),
        clock: Clock | None = None,
    ) -> None:
        super().__init__(name=f"capture-{camera_id}", daemon=True)
        self.camera_id = camera_id
        self.queue = queue or LatestQueue(2)
        self._factory = source_factory
        self._sinks = list(sinks)
        self._clock = clock or SystemClock()
        self._stop_event = threading.Event()
        self._restart = threading.Event()
        self._source: FrameSource | None = None
        self._failures = 0
        self._next_due = 0.0
        self._emitted: deque[float] = deque(maxlen=64)
        self.fps_target = max(1, int(fps_target))  # configured
        self.fps_current = self.fps_target  # adaptive (section 11)
        self.last_frame_at: float | None = None
        self.latency_ms: int | None = None
        self.reconnects = 0
        self.last_error: str | None = None
        self._ever_online = False
        self._lock = threading.Lock()

    # --- control -------------------------------------------------------------------------------
    def stop(self) -> None:
        self._stop_event.set()

    def request_restart(self) -> None:
        """`restart_camera` command: reopen the source on the next iteration."""
        self._restart.set()

    def set_fps(self, fps: int) -> None:
        with self._lock:
            self.fps_current = max(1, min(int(fps), self.fps_target))

    def set_fps_target(self, fps_target: int) -> None:
        with self._lock:
            self.fps_target = max(1, int(fps_target))
            self.fps_current = self.fps_target

    def add_sink(self, sink: FrameSink) -> None:
        self._sinks.append(sink)

    @property
    def stopped(self) -> bool:
        return self._stop_event.is_set()

    @property
    def resolution(self) -> tuple[int, int] | None:
        return self._source.resolution if self._source is not None else None

    # --- loop ----------------------------------------------------------------------------------
    def run(self) -> None:
        try:
            while not self._stop_event.is_set():
                self.step()
        finally:
            self._close()

    def step(self) -> Frame | None:
        """One iteration: (re)open if needed, read one frame, emit it if due. Returns the
        emitted frame (or None)."""
        if self._restart.is_set():
            self._restart.clear()
            self._close()
        if self._source is None and not self._open():
            return None
        assert self._source is not None
        image = self._source.read()
        if image is None:
            self.last_error = "stream interrupted"
            log.warning("camera_read_failed", camera_id=self.camera_id)
            self._close()
            self._backoff()
            return None
        self._failures = 0
        self._ever_online = True
        frame = Frame(self.camera_id, self._clock.time(), image)
        for sink in self._sinks:
            try:
                sink.push(frame)
            except Exception as exc:  # a broken sink must not stop capture
                log.warning("frame_sink_failed", camera_id=self.camera_id, error=str(exc))
        now = self._clock.monotonic()
        interval = 1.0 / self.fps_current
        if now + 1e-6 < self._next_due:
            return None  # skip: not due yet
        self._next_due = max(self._next_due + interval, now)
        with self._lock:
            self.last_frame_at = frame.ts
            self._emitted.append(now)
        self.queue.put(frame)
        return frame

    def _open(self) -> bool:
        try:
            source = self._factory()
            source.open()
        except (SourceError, OSError) as exc:
            self.last_error = str(exc)
            log.warning("camera_open_failed", camera_id=self.camera_id, error=str(exc))
            self._backoff()
            return False
        self._source = source
        self._next_due = self._clock.monotonic()
        if self._ever_online:
            self.reconnects += 1
        log.info("camera_opened", camera_id=self.camera_id, source=source.description)
        return True

    def _backoff(self) -> None:
        delay = RECONNECT_BACKOFF[min(self._failures, len(RECONNECT_BACKOFF) - 1)]
        self._failures += 1
        self._clock.wait(self._stop_event, delay)

    def _close(self) -> None:
        if self._source is not None:
            try:
                self._source.close()
            finally:
                self._source = None

    # --- stats ---------------------------------------------------------------------------------
    def measured_fps(self) -> float:
        with self._lock:
            now = self._clock.monotonic()
            recent = [t for t in self._emitted if now - t <= 10.0]
        if len(recent) < 2:
            return 0.0
        span = recent[-1] - recent[0]
        return round((len(recent) - 1) / span, 2) if span > 0 else 0.0

    def is_stale(self, now: float | None = None) -> bool:
        """No frames for more than 10 s: observations for this camera's tables are not sent."""
        now = self._clock.time() if now is None else now
        return self.last_frame_at is None or now - self.last_frame_at > STALE_AFTER_SEC

    def stats(self) -> CameraStats:
        if self.last_frame_at is None:
            status = "offline" if self.last_error else "unknown"
        else:
            status = "offline" if self.is_stale() else "online"
        return CameraStats(
            id=self.camera_id,
            status=status,
            fps=self.measured_fps(),
            last_frame_at=self.last_frame_at,
            latency_ms=self.latency_ms,
        )
