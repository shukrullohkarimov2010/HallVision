"""Queue zone counter (docs/04-cv-edge.md section 8): guests (not staff) inside the polygon,
sampled once every `fps` frames."""

from __future__ import annotations

from collections.abc import Sequence

from ..mapping.geometry import Point, point_in_polygon
from ..track.bytetrack import Track


class QueueCounter:
    def __init__(self, area_id: int, polygon: Sequence[Point], fps: int) -> None:
        self.area_id = area_id
        self.polygon = [(float(x), float(y)) for x, y in polygon]
        self.fps = max(1, int(fps))
        self._frames = 0

    def set_fps(self, fps: int) -> None:
        self.fps = max(1, int(fps))

    def update(self, tracks: Sequence[Track]) -> int | None:
        """Number of non-staff persons in the zone on every `fps`-th frame, otherwise None."""
        self._frames += 1
        if self._frames < self.fps:
            return None
        self._frames = 0
        return sum(1 for t in tracks if not t.is_staff and point_in_polygon(t.anchor, self.polygon))
