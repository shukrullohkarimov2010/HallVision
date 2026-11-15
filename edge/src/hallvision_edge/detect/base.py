"""Detector interface and COCO class sets (docs/04-cv-edge.md section 5)."""

from __future__ import annotations

from abc import ABC, abstractmethod
from dataclasses import dataclass

import numpy as np

PERSON = 0
# 39 bottle, 40 wine glass, 41 cup, 42 fork, 43 knife, 44 spoon, 45 bowl
TABLEWARE_CLASSES: frozenset[int] = frozenset({39, 40, 41, 42, 43, 44, 45})
# "food on the table": 49 orange, 52 hot dog, 53 pizza, 54 donut, 55 cake
FOOD_CLASSES: frozenset[int] = frozenset({49, 52, 53, 54, 55})

BoxNorm = tuple[float, float, float, float]


@dataclass(frozen=True)
class Detection:
    cls: int
    conf: float
    xyxy: BoxNorm  # normalized 0..1 (x1, y1, x2, y2)

    @property
    def center(self) -> tuple[float, float]:
        x1, y1, x2, y2 = self.xyxy
        return ((x1 + x2) / 2, (y1 + y2) / 2)


class Detector(ABC):
    name: str = "detector"
    version: str = "0"

    @abstractmethod
    def detect(self, image: np.ndarray) -> list[Detection]:
        """Detections on a BGR image, coordinates normalized to the frame size."""
