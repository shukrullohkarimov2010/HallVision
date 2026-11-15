"""Person tracking: thin wrapper over `supervision.ByteTrack` (docs/04-cv-edge.md section 5)."""

from __future__ import annotations

import warnings
from collections.abc import Sequence
from dataclasses import dataclass, field

import numpy as np

from ..detect.base import Detection
from ..mapping.geometry import Box, Point, anchor_point

with warnings.catch_warnings():
    warnings.simplefilter("ignore")
    import supervision as sv


@dataclass
class Track:
    tracker_id: int
    xyxy: Box
    conf: float
    anchor: Point = field(default=(0.0, 0.0))
    is_staff: bool = False

    def __post_init__(self) -> None:
        self.anchor = anchor_point(self.xyxy)


class PersonTracker:
    def __init__(self, fps: int) -> None:
        self.fps = max(1, int(fps))
        self._tracker = self._make()

    def _make(self) -> sv.ByteTrack:
        with warnings.catch_warnings():
            warnings.simplefilter("ignore")
            return sv.ByteTrack(
                track_activation_threshold=0.35,
                lost_track_buffer=int(2 * self.fps),
                minimum_matching_threshold=0.8,
                frame_rate=self.fps,
            )

    def set_fps(self, fps: int) -> None:
        """Adaptive FPS changed: the tracker buffers depend on it, so start over."""
        fps = max(1, int(fps))
        if fps != self.fps:
            self.fps = fps
            self._tracker = self._make()

    def update(self, persons: Sequence[Detection]) -> list[Track]:
        if persons:
            detections = sv.Detections(
                xyxy=np.array([p.xyxy for p in persons], dtype=np.float32),
                confidence=np.array([p.conf for p in persons], dtype=np.float32),
                class_id=np.array([p.cls for p in persons], dtype=int),
            )
        else:
            detections = sv.Detections.empty()
        result = self._tracker.update_with_detections(detections)
        tracks: list[Track] = []
        if result.tracker_id is None:
            return tracks
        confidences = result.confidence
        for i, tid in enumerate(result.tracker_id):
            if tid is None or int(tid) < 0:
                continue
            x1, y1, x2, y2 = (float(v) for v in result.xyxy[i])
            conf = float(confidences[i]) if confidences is not None else 1.0
            tracks.append(Track(int(tid), (x1, y1, x2, y2), conf))
        return tracks
