"""Ring of short video segments per camera (docs/04-cv-edge.md section 9):
`DATA_DIR/ring/{camera_id}/seg_{unix}.mp4`, 10 s each, width 640, 5 fps, kept for `HV_RING_SECONDS`.

The recorder is a `FrameSink` of the CaptureWorker, so it sees every decoded frame at the source
rate. The timeline is exact: frame i of a segment is at `start + i / fps` (frames are dropped or
repeated to keep 5 fps), which lets the clip assembler cut by wall-clock time."""

from __future__ import annotations

import shutil
import threading
from collections.abc import Iterator
from dataclasses import dataclass
from pathlib import Path

import cv2
import numpy as np
import structlog

from ..capture.sources import Frame
from ..clock import Clock, SystemClock

log = structlog.get_logger(__name__)

SEGMENT_SEC = 10.0
FPS = 5
WIDTH = 640


@dataclass(frozen=True)
class Segment:
    path: Path
    start: float  # UTC epoch seconds of its first frame
    frames: int

    @property
    def end(self) -> float:
        return self.start + self.frames / FPS

    def read(self) -> Iterator[tuple[float, np.ndarray]]:
        """(timestamp, BGR frame) pairs."""
        cap = cv2.VideoCapture(str(self.path))
        try:
            i = 0
            while True:
                ok, image = cap.read()
                if not ok or image is None:
                    return
                yield self.start + i / FPS, image
                i += 1
        finally:
            cap.release()


class SegmentRecorder:
    def __init__(
        self,
        camera_id: int,
        directory: Path,
        clock: Clock | None = None,
        retention_sec: float = 90.0,
        segment_sec: float = SEGMENT_SEC,
        enabled: bool = True,
    ) -> None:
        self.camera_id = camera_id
        self.directory = directory
        self._clock = clock or SystemClock()
        self.retention_sec = retention_sec
        self.segment_sec = segment_sec
        self.enabled = enabled
        self._lock = threading.RLock()
        self._segments: list[Segment] = []
        self._writer: cv2.VideoWriter | None = None
        self._path: Path | None = None
        self._start = 0.0
        self._written = 0
        self._size: tuple[int, int] | None = None
        shutil.rmtree(directory, ignore_errors=True)  # leftovers of a previous run: a gap anyway

    # --- FrameSink -------------------------------------------------------------------------------
    def push(self, frame: Frame) -> None:
        if not self.enabled:
            return
        with self._lock:
            if self._writer is not None and frame.ts - self._start >= self.segment_sec:
                self._close_segment()
            image = self._scaled(frame.image)
            if self._writer is None:
                self._open_segment(frame.ts, image)
            assert self._writer is not None
            due = int((frame.ts - self._start) * FPS) + 1 - self._written
            for _ in range(max(0, due)):
                self._writer.write(image)
                self._written += 1

    @staticmethod
    def _scaled(image: np.ndarray) -> np.ndarray:
        h, w = image.shape[:2]
        if w == WIDTH:
            return image
        new_h = max(2, int(round(h * WIDTH / w / 2)) * 2)
        return cv2.resize(image, (WIDTH, new_h), interpolation=cv2.INTER_AREA)

    def _open_segment(self, ts: float, image: np.ndarray) -> None:
        self.directory.mkdir(parents=True, exist_ok=True)
        h, w = image.shape[:2]
        path = self.directory / f"seg_{int(ts)}.mp4"
        writer = cv2.VideoWriter(str(path), cv2.VideoWriter.fourcc(*"mp4v"), FPS, (w, h))
        if not writer.isOpened():
            raise OSError(f"cannot write {path.name}")
        self._writer, self._path, self._start, self._written = writer, path, ts, 0
        self._size = (w, h)

    def _close_segment(self) -> None:
        writer, path = self._writer, self._path
        self._writer = self._path = None
        if writer is None or path is None:
            return
        writer.release()
        if self._written > 0:
            self._segments.append(Segment(path, self._start, self._written))
        else:
            path.unlink(missing_ok=True)
        self._prune()

    def _prune(self) -> None:
        cutoff = self._clock.time() - self.retention_sec
        keep: list[Segment] = []
        for seg in self._segments:
            if seg.end < cutoff:
                seg.path.unlink(missing_ok=True)
            else:
                keep.append(seg)
        self._segments = keep

    # --- control ---------------------------------------------------------------------------------
    def rotate(self) -> None:
        """Finish the running segment so that its frames can be read (the next frame starts a new
        one)."""
        with self._lock:
            self._close_segment()

    def segments(self) -> list[Segment]:
        with self._lock:
            return list(self._segments)

    def set_enabled(self, enabled: bool) -> None:
        with self._lock:
            if enabled == self.enabled:
                return
            self.enabled = enabled
            if not enabled:
                self.close(delete=True)

    def close(self, delete: bool = False) -> None:
        with self._lock:
            self._close_segment()
            if delete:
                for seg in self._segments:
                    seg.path.unlink(missing_ok=True)
                self._segments = []
