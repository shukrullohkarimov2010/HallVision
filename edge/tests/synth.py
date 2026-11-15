"""Synthetic video and image helpers for tests (no real cameras, no ML)."""

from __future__ import annotations

from collections.abc import Callable, Sequence
from pathlib import Path

import cv2
import numpy as np

BoxNorm = tuple[float, float, float, float]
GREEN = (0, 255, 0)  # BGR: "person" marker for the colour-marker FakeDetector
BLUE = (255, 0, 0)  # BGR: "cup" marker (tableware)


def blank(w: int = 320, h: int = 240, color: tuple[int, int, int] = (40, 40, 40)) -> np.ndarray:
    img = np.zeros((h, w, 3), np.uint8)
    img[:] = color
    return img


def draw_box(img: np.ndarray, box: BoxNorm, color: tuple[int, int, int]) -> None:
    h, w = img.shape[:2]
    x1, y1, x2, y2 = box
    cv2.rectangle(img, (int(x1 * w), int(y1 * h)), (int(x2 * w), int(y2 * h)), color, -1)


def make_video(
    path: Path,
    seconds: float,
    fps: float,
    painter: Callable[[float, np.ndarray], None] | None = None,
    size: tuple[int, int] = (320, 240),
) -> Path:
    """Write an mp4 where `painter(t, img)` draws the content of the frame at time t."""
    writer = cv2.VideoWriter(str(path), cv2.VideoWriter.fourcc(*"mp4v"), fps, size)
    assert writer.isOpened()
    n = int(round(seconds * fps))
    for i in range(n):
        img = blank(*size)
        cv2.putText(img, str(i), (5, 20), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (200, 200, 200), 1)
        if painter is not None:
            painter(i / fps, img)
        writer.write(img)
    writer.release()
    return path


def scenario_painter(
    steps: Sequence[tuple[float, Sequence[BoxNorm], Sequence[BoxNorm]]],
) -> Callable[[float, np.ndarray], None]:
    """steps = [(from_t, person_boxes, cup_boxes), ...] sorted by from_t."""

    def paint(t: float, img: np.ndarray) -> None:
        current = None
        for step in steps:
            if t >= step[0]:
                current = step
        if current is None:
            return
        for box in current[1]:
            draw_box(img, box, GREEN)
        for box in current[2]:
            draw_box(img, box, BLUE)

    return paint
