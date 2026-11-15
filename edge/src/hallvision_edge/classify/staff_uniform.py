"""Staff detection by uniform colour (docs/04-cv-edge.md section 6)."""

from __future__ import annotations

from collections import deque
from collections.abc import Iterable

import cv2
import numpy as np

from ..config import StaffDetection, UniformHsv
from ..mapping.geometry import Box

VOTE_WINDOW = 10
VOTE_MAJORITY = 0.6


def torso_crop(image: np.ndarray, box: Box) -> np.ndarray:
    """Torso of a person box: rows 15%..55% of the height, central 60% of the width."""
    h, w = image.shape[:2]
    x1, y1, x2, y2 = box
    bw, bh = (x2 - x1) * w, (y2 - y1) * h
    cx1 = int(round(x1 * w + 0.2 * bw))
    cx2 = int(round(x1 * w + 0.8 * bw))
    cy1 = int(round(y1 * h + 0.15 * bh))
    cy2 = int(round(y1 * h + 0.55 * bh))
    cx1, cx2 = max(0, cx1), min(w, cx2)
    cy1, cy2 = max(0, cy1), min(h, cy2)
    return image[cy1:cy2, cx1:cx2]


def _channel_mask(channel: np.ndarray, lo: int, hi: int) -> np.ndarray:
    if lo <= hi:
        return (channel >= lo) & (channel <= hi)
    return (channel >= lo) | (channel <= hi)  # hue range wrapping around red (e.g. [170, 10])


def uniform_ratio(crop: np.ndarray, hsv_range: UniformHsv) -> float:
    """Share of crop pixels inside the uniform HSV range (OpenCV H 0..179, S/V 0..255)."""
    if crop.size == 0:
        return 0.0
    hsv = cv2.cvtColor(crop, cv2.COLOR_BGR2HSV)
    mask = (
        _channel_mask(hsv[..., 0], hsv_range.h[0], hsv_range.h[1])
        & _channel_mask(hsv[..., 1], hsv_range.s[0], hsv_range.s[1])
        & _channel_mask(hsv[..., 2], hsv_range.v[0], hsv_range.v[1])
    )
    return float(mask.mean())


class StaffClassifier:
    """Per-frame colour vote + sliding majority vote per track (last 10 frames, >= 60%)."""

    def __init__(self, settings: StaffDetection) -> None:
        self.settings = settings
        self._votes: dict[int, deque[bool]] = {}
        self._last_seen: dict[int, int] = {}
        self._frame = 0

    def update_settings(self, settings: StaffDetection) -> None:
        if settings != self.settings:
            self.settings = settings
            self._votes.clear()

    def frame_vote(self, image: np.ndarray, box: Box) -> bool:
        ratio = uniform_ratio(torso_crop(image, box), self.settings.uniform_hsv)
        return ratio >= self.settings.min_ratio

    def is_staff(self, image: np.ndarray, tracker_id: int, box: Box) -> bool:
        if self.settings.mode == "app":
            return False  # staff confirm the approach with the app button instead
        self._last_seen[tracker_id] = self._frame
        votes = self._votes.setdefault(tracker_id, deque(maxlen=VOTE_WINDOW))
        votes.append(self.frame_vote(image, box))
        return sum(votes) >= VOTE_MAJORITY * len(votes)

    def end_frame(self, active_ids: Iterable[int], forget_after: int = 30) -> None:
        """Drop the vote history of tracks unseen for `forget_after` frames (lost tracks can come
        back within ByteTrack's buffer, so history is not dropped immediately)."""
        self._frame += 1
        for tid in active_ids:
            self._last_seen[tid] = self._frame
        for tid in [t for t, seen in self._last_seen.items() if self._frame - seen > forget_after]:
            self._last_seen.pop(tid, None)
            self._votes.pop(tid, None)
