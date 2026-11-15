"""One-minute flow buckets per (camera_id, area_id, bucket_start) -> `POST /flow` items."""

from __future__ import annotations

import math
from collections.abc import Sequence
from dataclasses import dataclass, field
from typing import Any

from ..clock import iso_utc
from ..config import CameraConfig
from ..track.bytetrack import Track
from .line_counter import LineCounter
from .queue_counter import QueueCounter

BUCKET_SEC = 60


def bucket_start_of(ts: float) -> int:
    return int(math.floor(ts / BUCKET_SEC)) * BUCKET_SEC


@dataclass
class _Bucket:
    start: int
    frames: int = 0
    present_sum: int = 0
    present_max: int = 0
    in_count: dict[int, int] = field(default_factory=dict)
    out_count: dict[int, int] = field(default_factory=dict)
    queue: dict[int, list[int]] = field(default_factory=dict)


class FlowAggregator:
    """Collects `in/out` per entrance line, `queue_*` per queue area and `present_*` per camera
    (persons outside ignore areas; `area_id` is null). A bucket is returned when the next minute
    starts (`update`/`tick`) or at shutdown (`flush`)."""

    def __init__(
        self,
        camera_id: int,
        lines: Sequence[LineCounter] = (),
        queues: Sequence[QueueCounter] = (),
    ) -> None:
        self.camera_id = camera_id
        self.lines = list(lines)
        self.queues = list(queues)
        self._bucket: _Bucket | None = None

    @classmethod
    def from_camera(cls, camera: CameraConfig, fps: int) -> FlowAggregator:
        lines: list[LineCounter] = []
        queues: list[QueueCounter] = []
        for area in camera.areas:
            g = area.geometry
            if area.type == "entrance_line" and g.p1 and g.p2:
                lines.append(LineCounter(area.id, g.p1, g.p2, g.in_side or "left"))
            elif area.type == "queue_area" and g.polygon:
                queues.append(QueueCounter(area.id, g.polygon, fps))
        return cls(camera.id, lines, queues)

    def set_fps(self, fps: int) -> None:
        for queue in self.queues:
            queue.set_fps(fps)

    def update(self, ts: float, tracks: Sequence[Track]) -> list[dict[str, Any]]:
        """Add one processed frame; returns the buckets that were completed by it."""
        done = self.tick(ts)
        if self._bucket is None:
            self._bucket = _Bucket(bucket_start_of(ts))
        bucket = self._bucket
        bucket.frames += 1
        bucket.present_sum += len(tracks)
        bucket.present_max = max(bucket.present_max, len(tracks))
        for line in self.lines:
            n_in, n_out = line.update(ts, tracks)
            bucket.in_count[line.area_id] = bucket.in_count.get(line.area_id, 0) + n_in
            bucket.out_count[line.area_id] = bucket.out_count.get(line.area_id, 0) + n_out
        for queue in self.queues:
            sample = queue.update(tracks)
            if sample is not None:
                bucket.queue.setdefault(queue.area_id, []).append(sample)
        return done

    def tick(self, now: float) -> list[dict[str, Any]]:
        """Finish the current bucket if `now` is already in a later minute."""
        if self._bucket is not None and bucket_start_of(now) > self._bucket.start:
            return self._close()
        return []

    def flush(self) -> list[dict[str, Any]]:
        """Shutdown / reconfiguration: emit the partial bucket (the server upserts by key)."""
        return self._close() if self._bucket is not None else []

    def _close(self) -> list[dict[str, Any]]:
        bucket, self._bucket = self._bucket, None
        if bucket is None or bucket.frames == 0:
            return []
        start = iso_utc(bucket.start, millis=False)
        items = [
            self._item(
                None,
                start,
                present_avg=round(bucket.present_sum / bucket.frames, 2),
                present_max=bucket.present_max,
            )
        ]
        for line in self.lines:
            items.append(
                self._item(
                    line.area_id,
                    start,
                    n_in=bucket.in_count.get(line.area_id, 0),
                    n_out=bucket.out_count.get(line.area_id, 0),
                )
            )
        for queue in self.queues:
            samples = bucket.queue.get(queue.area_id)
            if samples:
                items.append(
                    self._item(
                        queue.area_id,
                        start,
                        queue_avg=round(sum(samples) / len(samples), 2),
                        queue_max=max(samples),
                    )
                )
        return items

    def _item(
        self,
        area_id: int | None,
        start: str,
        n_in: int = 0,
        n_out: int = 0,
        present_avg: float | None = None,
        present_max: int | None = None,
        queue_avg: float | None = None,
        queue_max: int | None = None,
    ) -> dict[str, Any]:
        return {
            "camera_id": self.camera_id,
            "area_id": area_id,
            "bucket_start": start,
            "in": n_in,
            "out": n_out,
            "present_avg": present_avg,
            "present_max": present_max,
            "queue_avg": queue_avg,
            "queue_max": queue_max,
        }
