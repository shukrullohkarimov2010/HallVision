"""Frame sources: RTSP cameras and video files (docs/04-cv-edge.md sections 3 and 12)."""

from __future__ import annotations

import os
from abc import ABC, abstractmethod
from dataclasses import dataclass, field
from pathlib import Path

import cv2
import numpy as np

from ..clock import Clock, SystemClock
from ..config import CameraConfig
from ..logging_setup import redact


class SourceError(RuntimeError):
    """The source cannot be opened (message never contains credentials)."""


@dataclass(frozen=True)
class Frame:
    camera_id: int
    ts: float  # UTC epoch seconds at capture time
    image: np.ndarray = field(repr=False)

    @property
    def width(self) -> int:
        return int(self.image.shape[1])

    @property
    def height(self) -> int:
        return int(self.image.shape[0])


class FrameSource(ABC):
    @abstractmethod
    def open(self) -> None:
        """Open the source; raise SourceError on failure."""

    @abstractmethod
    def read(self) -> np.ndarray | None:
        """Next BGR frame, or None when the stream broke (the worker reconnects)."""

    @abstractmethod
    def close(self) -> None: ...

    @property
    @abstractmethod
    def description(self) -> str:
        """Human readable, credential-free description."""

    @property
    def resolution(self) -> tuple[int, int] | None:
        return None


class RtspSource(FrameSource):
    """`cv2.VideoCapture` with the FFmpeg backend over TCP. Every frame is decoded (grab) so the
    newest one is always returned; frame skipping to `fps_target` is done by the CaptureWorker."""

    def __init__(self, url: str, open_timeout_ms: int = 10_000) -> None:
        self._url = url
        self._timeout = open_timeout_ms
        self._cap: cv2.VideoCapture | None = None
        self._size: tuple[int, int] | None = None

    @property
    def description(self) -> str:
        return redact(self._url)

    @property
    def resolution(self) -> tuple[int, int] | None:
        return self._size

    def open(self) -> None:
        os.environ.setdefault("OPENCV_FFMPEG_CAPTURE_OPTIONS", "rtsp_transport;tcp")
        cap = cv2.VideoCapture(
            self._url,
            cv2.CAP_FFMPEG,
            [
                cv2.CAP_PROP_OPEN_TIMEOUT_MSEC,
                self._timeout,
                cv2.CAP_PROP_READ_TIMEOUT_MSEC,
                self._timeout,
            ],
        )
        if not cap.isOpened():
            cap.release()
            raise SourceError(f"cannot open {self.description}")
        self._cap = cap
        w, h = int(cap.get(cv2.CAP_PROP_FRAME_WIDTH)), int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT))
        self._size = (w, h) if w > 0 and h > 0 else None

    def read(self) -> np.ndarray | None:
        if self._cap is None:
            return None
        ok, image = self._cap.read()
        if not ok or image is None:
            return None
        self._size = (int(image.shape[1]), int(image.shape[0]))
        return image

    def close(self) -> None:
        if self._cap is not None:
            self._cap.release()
            self._cap = None


class FileSource(FrameSource):
    """Video file played in a loop at real speed multiplied by `speed` (dev and CI)."""

    def __init__(
        self, path: str | Path, loop: bool = True, speed: float = 1.0, clock: Clock | None = None
    ) -> None:
        self._path = Path(path)
        self._loop = loop
        self._speed = max(speed, 1e-3)
        self._clock = clock or SystemClock()
        self._cap: cv2.VideoCapture | None = None
        self._fps = 25.0
        self._index = 0
        self._start = 0.0
        self._size: tuple[int, int] | None = None

    @property
    def description(self) -> str:
        return f"file:{self._path}"

    @property
    def resolution(self) -> tuple[int, int] | None:
        return self._size

    @property
    def source_fps(self) -> float:
        return self._fps

    def open(self) -> None:
        if not self._path.is_file():
            raise SourceError(f"video file not found: {self._path}")
        cap = cv2.VideoCapture(str(self._path))
        if not cap.isOpened():
            cap.release()
            raise SourceError(f"cannot open {self.description}")
        fps = float(cap.get(cv2.CAP_PROP_FPS) or 0.0)
        self._fps = fps if 0.5 <= fps <= 240 else 25.0
        self._cap = cap
        self._index = 0
        self._start = self._clock.monotonic()

    def read(self) -> np.ndarray | None:
        if self._cap is None:
            return None
        ok, image = self._cap.read()
        if (not ok or image is None) and self._loop:
            self._cap.set(cv2.CAP_PROP_POS_FRAMES, 0)
            ok, image = self._cap.read()
        if not ok or image is None:
            return None
        # Pace playback: frame i is due at start + i / (fps * speed).
        due = self._start + self._index / (self._fps * self._speed)
        delay = due - self._clock.monotonic()
        if delay > 0:
            self._clock.sleep(delay)
        self._index += 1
        self._size = (int(image.shape[1]), int(image.shape[0]))
        return image

    def close(self) -> None:
        if self._cap is not None:
            self._cap.release()
            self._cap = None


def make_source(
    camera: CameraConfig, clock: Clock | None = None, speed: float = 1.0
) -> FrameSource:
    if camera.source_type == "file":
        if not camera.file_path:
            raise SourceError(f"camera {camera.id}: file_path is empty")
        return FileSource(camera.file_path, loop=True, speed=speed, clock=clock)
    if not camera.url:
        raise SourceError(f"camera {camera.id}: url is empty")
    return RtspSource(camera.url)
