"""Entrance line crossing counter (docs/04-cv-edge.md section 8).

A crossing is counted when the sign of the cross product of the track anchor changes, the track has
lived for at least `min_age` frames, the anchor moved at most `max_step` (fraction of the frame)
since the previous frame (protection against ID switches / jumps), and the same track was not
counted during the last `cooldown_sec`.
"""

from __future__ import annotations

from collections.abc import Sequence
from dataclasses import dataclass

from ..mapping.geometry import Point, distance, side_sign
from ..track.bytetrack import Track

MIN_AGE_FRAMES = 5
MAX_STEP = 0.2
COOLDOWN_SEC = 5.0
FORGET_AFTER_SEC = 30.0


def in_side_sign(in_side: str) -> int:
    """Sign of `side_sign` that belongs to the `in_side` half-plane.

    "left" is left of the direction p1 -> p2 as seen on screen (image y points down), which is a
    negative cross product (docs/decisions/edge.md, T31)."""
    return -1 if in_side == "left" else 1


@dataclass
class _TrackState:
    sign: int
    anchor: Point
    age: int = 1
    last_counted: float | None = None
    last_seen: float = 0.0


class LineCounter:
    def __init__(
        self,
        area_id: int,
        p1: Point,
        p2: Point,
        in_side: str = "left",
        min_age: int = MIN_AGE_FRAMES,
        max_step: float = MAX_STEP,
        cooldown_sec: float = COOLDOWN_SEC,
    ) -> None:
        self.area_id = area_id
        self.p1 = p1
        self.p2 = p2
        self.in_sign = in_side_sign(in_side)
        self.min_age = min_age
        self.max_step = max_step
        self.cooldown_sec = cooldown_sec
        self._tracks: dict[int, _TrackState] = {}

    def update(self, ts: float, tracks: Sequence[Track]) -> tuple[int, int]:
        """Process one frame; returns (in, out) crossings counted on it."""
        n_in = n_out = 0
        for track in tracks:
            sign = side_sign(self.p1, self.p2, track.anchor)
            state = self._tracks.get(track.tracker_id)
            if state is None:
                if sign != 0:
                    self._tracks[track.tracker_id] = _TrackState(sign, track.anchor, 1, None, ts)
                continue
            state.age += 1
            step = distance(state.anchor, track.anchor)
            state.anchor = track.anchor
            state.last_seen = ts
            if sign == 0 or sign == state.sign:
                continue  # on the line, or still on the same side
            state.sign = sign
            if state.age < self.min_age or step > self.max_step:
                continue
            if state.last_counted is not None and ts - state.last_counted < self.cooldown_sec:
                continue
            state.last_counted = ts
            if sign == self.in_sign:
                n_in += 1
            else:
                n_out += 1
        self._forget(ts)
        return n_in, n_out

    def _forget(self, ts: float) -> None:
        stale = [k for k, s in self._tracks.items() if ts - s.last_seen > FORGET_AFTER_SEC]
        for key in stale:
            del self._tracks[key]
