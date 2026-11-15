"""FakeDetector: returns scripted boxes instead of running a model (tests, CI, simulator)."""

from __future__ import annotations

from collections.abc import Callable, Sequence

import cv2
import numpy as np

from .base import PERSON, Detection, Detector

HsvRange = tuple[tuple[int, int, int], tuple[int, int, int]]

# Colour markers drawn by the synthetic video generator: pure green = person, pure blue = cup.
DEFAULT_MARKERS: dict[int, HsvRange] = {
    PERSON: ((50, 150, 150), (70, 255, 255)),
    41: ((110, 150, 150), (130, 255, 255)),
}


class FakeDetector(Detector):
    name = "fake"
    version = "1"

    def __init__(self, fn: Callable[[np.ndarray], list[Detection]]) -> None:
        self._fn = fn
        self.calls = 0

    def detect(self, image: np.ndarray) -> list[Detection]:
        self.calls += 1
        return list(self._fn(image))

    @classmethod
    def constant(cls, detections: Sequence[Detection]) -> FakeDetector:
        return cls(lambda _img: list(detections))

    @classmethod
    def from_sequence(
        cls, frames: Sequence[Sequence[Detection]], loop: bool = False
    ) -> FakeDetector:
        """i-th call returns frames[i] (empty after the end unless `loop`)."""
        state = {"i": 0}

        def fn(_img: np.ndarray) -> list[Detection]:
            i = state["i"]
            state["i"] += 1
            if loop and frames:
                i %= len(frames)
            return list(frames[i]) if i < len(frames) else []

        return cls(fn)

    @classmethod
    def color_markers(
        cls,
        markers: dict[int, HsvRange] | None = None,
        conf: float = 0.9,
        min_area: float = 0.0005,
    ) -> FakeDetector:
        """Detects solid colour rectangles (synthetic video): boxes come from the scenario that
        painted the video, which exercises the whole pipeline without ML."""
        table = markers or DEFAULT_MARKERS

        def fn(img: np.ndarray) -> list[Detection]:
            h, w = img.shape[:2]
            hsv = cv2.cvtColor(img, cv2.COLOR_BGR2HSV)
            out: list[Detection] = []
            for cls_id, (lo, hi) in table.items():
                mask = cv2.inRange(hsv, np.array(lo, np.uint8), np.array(hi, np.uint8))
                contours, _ = cv2.findContours(mask, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
                for contour in contours:
                    x, y, bw, bh = cv2.boundingRect(contour)
                    if bw * bh < min_area * w * h:
                        continue
                    box = (x / w, y / h, (x + bw) / w, (y + bh) / h)
                    out.append(Detection(cls_id, conf, box))
            return sorted(out, key=lambda d: (d.cls, d.xyxy))

        return cls(fn)
