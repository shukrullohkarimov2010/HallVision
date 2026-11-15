"""Decides when a smoothed table state becomes an observation (docs/04-cv-edge.md section 7)."""

from __future__ import annotations

import uuid
from collections.abc import Iterable
from dataclasses import dataclass
from typing import Any

from ..clock import iso_utc
from .smoothing import RoiSample, SmoothedState, TableSmoother


@dataclass
class _TableTrack:
    smoother: TableSmoother
    last_key: tuple[int, int, bool] | None = None
    last_sent_at: float | None = None


class ObservationEmitter:
    """One per camera. An observation is produced when (people_count, staff_count, tableware)
    changed since the last sent one, or `obs_heartbeat_sec` passed since the last sending."""

    def __init__(
        self,
        camera_id: int,
        table_ids: Iterable[int],
        smoothing_sec: float = 3.0,
        obs_heartbeat_sec: float = 10.0,
    ) -> None:
        self.camera_id = camera_id
        self.smoothing_sec = smoothing_sec
        self.obs_heartbeat_sec = obs_heartbeat_sec
        self._tables: dict[int, _TableTrack] = {
            tid: _TableTrack(TableSmoother(smoothing_sec)) for tid in table_ids
        }

    @property
    def table_ids(self) -> list[int]:
        return list(self._tables)

    def reconfigure(
        self, table_ids: Iterable[int], smoothing_sec: float, obs_heartbeat_sec: float
    ) -> None:
        """New config: keep the state of tables that stay, add/remove the others."""
        wanted = list(table_ids)
        if smoothing_sec != self.smoothing_sec:
            self._tables = {}
        self.smoothing_sec = smoothing_sec
        self.obs_heartbeat_sec = obs_heartbeat_sec
        self._tables = {
            tid: self._tables.get(tid) or _TableTrack(TableSmoother(smoothing_sec))
            for tid in wanted
        }

    def add(self, table_id: int, sample: RoiSample) -> None:
        track = self._tables.get(table_id)
        if track is not None:
            track.smoother.add(sample)

    def collect(self, now: float) -> list[dict[str, Any]]:
        """Observations due at frame time `now` (API format, `03-api.md` section 10)."""
        out: list[dict[str, Any]] = []
        for table_id, track in self._tables.items():
            state = track.smoother.state()
            if state is None:
                continue
            changed = state.key != track.last_key
            heartbeat = (
                track.last_sent_at is None or now - track.last_sent_at >= self.obs_heartbeat_sec
            )
            if not (changed or heartbeat):
                continue
            track.last_key = state.key
            track.last_sent_at = now
            out.append(self._item(table_id, state))
        return out

    def _item(self, table_id: int, state: SmoothedState) -> dict[str, Any]:
        return {
            "uuid": str(uuid.uuid4()),
            "camera_id": self.camera_id,
            "table_id": table_id,
            "occurred_at": iso_utc(state.occurred_at),
            "people_count": state.people_count,
            "staff_count": state.staff_count,
            "tableware": state.tableware,
            "confidence": state.confidence,
            "occluded": False,
        }
