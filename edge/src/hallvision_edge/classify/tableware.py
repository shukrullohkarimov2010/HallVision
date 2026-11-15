"""Tableware / food on a table (docs/04-cv-edge.md sections 4 and 5)."""

from __future__ import annotations

from collections.abc import Iterable, Sequence

from ..detect.base import FOOD_CLASSES, TABLEWARE_CLASSES, Detection
from ..mapping.geometry import Point, point_in_polygon

TABLEWARE_CONF = 0.30
TABLE_ITEM_CLASSES: frozenset[int] = TABLEWARE_CLASSES | FOOD_CLASSES


def tableware_detections(detections: Iterable[Detection]) -> list[Detection]:
    """Dishes, cutlery, glasses and food with confidence >= 0.30."""
    return [d for d in detections if d.cls in TABLE_ITEM_CLASSES and d.conf >= TABLEWARE_CONF]


def tableware_in_roi(items: Iterable[Detection], polygon: Sequence[Point]) -> bool:
    """True if the centre of any item lies inside the (unexpanded) table polygon."""
    return any(point_in_polygon(d.center, polygon) for d in items)
