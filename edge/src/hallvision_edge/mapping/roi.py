"""Table ROIs and camera areas (docs/04-cv-edge.md sections 5 and 8)."""

from __future__ import annotations

from collections.abc import Iterable, Sequence
from dataclasses import dataclass

from ..config import AreaConfig, CameraConfig
from .geometry import (
    Point,
    distance,
    point_in_polygon,
    polygon_area,
    polygon_centroid,
    scale_polygon,
)

ROI_SCALE = 1.08  # roi_margin ~0.015 of the frame, as scaling from the centroid


@dataclass(frozen=True)
class Roi:
    table_id: int
    polygon: tuple[Point, ...]
    expanded: tuple[Point, ...]
    centroid: Point
    area: float

    @classmethod
    def create(cls, table_id: int, polygon: Sequence[Point]) -> Roi:
        poly = tuple((float(x), float(y)) for x, y in polygon)
        return cls(
            table_id=table_id,
            polygon=poly,
            expanded=tuple(scale_polygon(poly, ROI_SCALE)),
            centroid=polygon_centroid(poly),
            area=polygon_area(poly),
        )

    def contains(self, point: Point) -> bool:
        """Membership test for persons (expanded polygon)."""
        return point_in_polygon(point, self.expanded)


def build_rois(camera: CameraConfig) -> list[Roi]:
    return [Roi.create(r.table_id, r.polygon) for r in camera.rois]


def assign_roi(anchor: Point, rois: Iterable[Roi]) -> int | None:
    """Table id of the ROI containing the anchor; several -> nearest centroid, then smaller area."""
    candidates = [r for r in rois if r.contains(anchor)]
    if not candidates:
        return None
    best = min(candidates, key=lambda r: (round(distance(anchor, r.centroid), 9), r.area))
    return best.table_id


def area_polygons(areas: Iterable[AreaConfig], area_type: str) -> list[list[Point]]:
    return [
        list(a.geometry.polygon)
        for a in areas
        if a.type == area_type and a.geometry.polygon is not None
    ]


def in_any_polygon(point: Point, polygons: Iterable[Sequence[Point]]) -> bool:
    return any(point_in_polygon(point, poly) for poly in polygons)
