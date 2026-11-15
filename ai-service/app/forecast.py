"""Pure, deterministic forecast heuristics (docs/06-business-logic.md section 6)."""

from __future__ import annotations

import math
from datetime import UTC, datetime, timedelta
from zoneinfo import ZoneInfo

import numpy as np

from .schemas import (
    OCCUPIED_STATUSES,
    FlowBucket,
    FlowHour,
    FlowRequest,
    FlowResponse,
    ForecastTable,
    HistorySession,
    Method,
    NextFree,
    TableForecast,
    TableReleaseRequest,
    TableReleaseResponse,
)
from .timeutil import iso_z

DEFAULT_SERVICE_SECONDS = 75 * 60
MIN_COHORT = 8
HOUR_WINDOW = 2
MIN_REMAINING_OVERDUE = 300
DEFAULT_OVERDUE_REMAINING = 600
MIN_LONGER_SESSIONS = 5
SOON_FREE_SECONDS = 600
DEFAULT_CLEANING_SECONDS = 300
MIN_CLEANING_SAMPLES = 3
MIN_CLEANING_REMAINING = 60

FLOW_HORIZON_HOURS = 6
FLOW_WINDOW_DAYS = 56
FLOW_MIN_HISTORY_DAYS = 14
TREND_MIN, TREND_MAX = 0.7, 1.3


def guests_bucket(guests: int) -> int:
    """1-2 -> 0, 3-4 -> 1, 5+ -> 2 (0 guests is treated like the smallest bucket)."""
    if guests <= 2:
        return 0
    return 1 if guests <= 4 else 2


def day_type(dow: int) -> str:
    return "weekend" if dow >= 6 else "weekday"


def _hour_distance(a: int, b: int) -> int:
    d = abs(a - b)
    return min(d, 24 - d)


def select_cohort(
    history: list[HistorySession], guests: int, dow: int, hour: int
) -> list[HistorySession] | None:
    """Cohort with progressive widening; None when even the widest has < MIN_COHORT sessions."""
    bucket = guests_bucket(guests)
    same_bucket = [s for s in history if guests_bucket(s.guests_peak) == bucket]
    same_day = [s for s in same_bucket if day_type(s.dow) == day_type(dow)]
    narrow = [s for s in same_day if _hour_distance(s.seated_hour, hour) <= HOUR_WINDOW]
    for candidate in (narrow, same_day, same_bucket):
        if len(candidate) >= MIN_COHORT:
            return candidate
    return None


def _round(x: float) -> int:
    return int(math.floor(x + 0.5))


def _forecast_occupied(
    table: ForecastTable, now: datetime, history: list[HistorySession]
) -> tuple[int, Method, int]:
    assert table.seated_at is not None and table.hour_of_day is not None and table.dow is not None
    cohort = select_cohort(history, table.guests, table.dow, table.hour_of_day)
    elapsed = max(0.0, (now - table.seated_at).total_seconds())
    if cohort is None:
        typical = float(DEFAULT_SERVICE_SECONDS)
        durations = np.array([], dtype=float)
        method: Method = "default"
        size = 0
    else:
        durations = np.array([s.service_seconds for s in cohort], dtype=float)
        typical = float(np.median(durations))
        method = "cohort_median"
        size = len(cohort)
    if elapsed < typical:
        remaining = typical - elapsed
    else:
        longer = durations[durations > elapsed]
        if len(longer) < MIN_LONGER_SESSIONS:
            p25 = float(DEFAULT_OVERDUE_REMAINING)
        else:
            p25 = float(np.percentile(longer - elapsed, 25))
        remaining = max(float(MIN_REMAINING_OVERDUE), p25)
    return _round(remaining), method, size


def _forecast_cleaning(
    table: ForecastTable, now: datetime, history: list[HistorySession]
) -> tuple[int, Method, int]:
    assert table.cleaning_started_at is not None
    samples = [s.cleaning_seconds for s in history if s.cleaning_seconds is not None]
    if len(samples) >= MIN_CLEANING_SAMPLES:
        median = float(np.median(np.array(samples, dtype=float)))
        method: Method = "cohort_median"
    else:
        median = float(DEFAULT_CLEANING_SECONDS)
        method = "default"
    elapsed = max(0.0, (now - table.cleaning_started_at).total_seconds())
    return _round(max(float(MIN_CLEANING_REMAINING), median - elapsed)), method, len(samples)


def forecast_table_release(req: TableReleaseRequest) -> TableReleaseResponse:
    now = req.now
    results: list[TableForecast] = []
    best: tuple[datetime, int] | None = None
    for t in req.tables:
        remaining: int | None
        method: Method = "default"
        size = 0
        if t.status == "free":
            remaining = 0
        elif t.status in OCCUPIED_STATUSES:
            remaining, method, size = _forecast_occupied(t, now, req.history)
        elif t.status == "cleaning":
            remaining, method, size = _forecast_cleaning(t, now, req.history)
        else:  # unknown / reserved: no basis for a forecast
            remaining = None
        predicted = None if remaining is None else now + timedelta(seconds=remaining)
        # A free table is not "soon free": the backend already counts it as free.
        soon = remaining is not None and t.status != "free" and remaining <= SOON_FREE_SECONDS
        results.append(
            TableForecast(
                table_id=t.table_id,
                status=t.status,
                remaining_seconds=remaining,
                predicted_free_at=None if predicted is None else iso_z(predicted),
                method=method,
                soon_free=soon,
                cohort_size=size,
            )
        )
        if (
            t.status in OCCUPIED_STATUSES
            and predicted is not None
            and (best is None or predicted < best[0])
        ):
            best = (predicted, t.table_id)
    next_free = (
        None if best is None else NextFree(table_id=best[1], predicted_free_at=iso_z(best[0]))
    )
    return TableReleaseResponse(generated_at=iso_z(now), tables=results, next_free=next_free)


# --------------------------------------------------------------------------- flow


def _mean(values: list[float]) -> float | None:
    return float(np.mean(values)) if values else None


def _window_sum(
    buckets: list[FlowBucket], start: datetime, end: datetime, attr: str
) -> float | None:
    vals = [
        float(getattr(b, attr))
        for b in buckets
        if start <= b.bucket_start < end and getattr(b, attr) is not None
    ]
    return float(sum(vals)) if vals else None


def trend_coefficient(buckets: list[FlowBucket], now: datetime) -> float:
    """`now` must be hour-aligned so every 7-day window holds the same number of buckets.

    k = clamp(sum_last_7d / avg(sum of the same 7-day window 1..4 weeks earlier), 0.7, 1.3)."""
    week = timedelta(days=7)
    if not buckets:
        return 1.0
    earliest = min(b.bucket_start for b in buckets)
    for attr in ("guests_in", "occupancy"):
        last = _window_sum(buckets, now - week, now, attr)
        # Only comparison windows fully covered by the history take part in the average.
        prev_sums = [
            s
            for i in range(1, 5)
            if now - week * (i + 1) >= earliest
            and (s := _window_sum(buckets, now - week * (i + 1), now - week * i, attr)) is not None
        ]
        if last is None and not prev_sums:
            continue
        if not prev_sums:
            return 1.0
        prev_avg = float(np.mean(prev_sums))
        if prev_avg <= 0:
            return 1.0
        return float(min(TREND_MAX, max(TREND_MIN, (last or 0.0) / prev_avg)))
    return 1.0


def forecast_flow(req: FlowRequest) -> FlowResponse:
    now = req.now.astimezone(UTC)
    tz = ZoneInfo(req.timezone)
    hour_len = timedelta(hours=1)
    # Only completed hourly buckets inside the 8-week window are used.
    window_start = now - timedelta(days=FLOW_WINDOW_DAYS)
    done = [b for b in req.history if b.bucket_start + hour_len <= now]
    if not done or now - min(b.bucket_start for b in done) < timedelta(days=FLOW_MIN_HISTORY_DAYS):
        return FlowResponse(
            generated_at=iso_z(now),
            flow_next_hours=None,
            trend_k=None,
            reason="insufficient_history",
        )
    recent = [b for b in done if b.bucket_start >= window_start]

    slots_guests: dict[tuple[int, int], list[float]] = {}
    slots_occ: dict[tuple[int, int], list[float]] = {}
    for b in recent:
        local = b.bucket_start.astimezone(tz)
        key = (local.isoweekday(), local.hour)
        if b.guests_in is not None:
            slots_guests.setdefault(key, []).append(float(b.guests_in))
        if b.occupancy is not None:
            slots_occ.setdefault(key, []).append(float(b.occupancy))

    last_full_hour = now.replace(minute=0, second=0, microsecond=0)
    k = trend_coefficient(recent, last_full_hour)
    first = last_full_hour + hour_len
    hours: list[FlowHour] = []
    for i in range(FLOW_HORIZON_HOURS):
        start = first + hour_len * i
        local = start.astimezone(tz)
        key = (local.isoweekday(), local.hour)
        g = _mean(slots_guests.get(key, []))
        o = _mean(slots_occ.get(key, []))
        hours.append(
            FlowHour(
                hour=iso_z(start),
                expected_guests_in=None if g is None else round(g * k, 1),
                expected_occupancy=None if o is None else round(min(1.0, o * k), 4),
            )
        )
    return FlowResponse(
        generated_at=iso_z(now), flow_next_hours=hours, trend_k=round(k, 4), reason=None
    )
