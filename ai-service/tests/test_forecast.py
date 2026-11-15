from datetime import UTC, datetime, timedelta
from typing import Any

import pytest
from fastapi.testclient import TestClient

from app.config import get_settings
from app.main import app

KEY = {"X-Internal-Key": "secret-key"}
# Monday 2026-11-16 12:00 UTC
NOW = datetime(2026, 11, 16, 12, 0, 0, tzinfo=UTC)


@pytest.fixture(autouse=True)
def _key(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setenv("AI_SERVICE_KEY", "secret-key")
    get_settings.cache_clear()


def z(dt: datetime) -> str:
    return dt.strftime("%Y-%m-%dT%H:%M:%SZ")


def sess(
    seconds: int = 3600, guests: int = 2, hour: int = 12, dow: int = 1, cleaning: int | None = None
) -> dict[str, Any]:
    d: dict[str, Any] = {
        "service_seconds": seconds,
        "guests_peak": guests,
        "seated_hour": hour,
        "dow": dow,
    }
    if cleaning is not None:
        d["cleaning_seconds"] = cleaning
    return d


def occupied(
    table_id: int, minutes_ago: float, guests: int = 2, status: str = "seated"
) -> dict[str, Any]:
    return {
        "table_id": table_id,
        "status": status,
        "seated_at": z(NOW - timedelta(minutes=minutes_ago)),
        "guests": guests,
        "hour_of_day": 12,
        "dow": 1,
    }


def call(tables: list[dict[str, Any]], history: list[dict[str, Any]]) -> dict[str, Any]:
    r = TestClient(app).post(
        "/forecast/table-release",
        headers=KEY,
        json={"now": z(NOW), "tables": tables, "history": history},
    )
    assert r.status_code == 200, r.text
    body: dict[str, Any] = r.json()
    return body


def by_id(body: dict[str, Any], table_id: int) -> dict[str, Any]:
    return next(t for t in body["tables"] if t["table_id"] == table_id)


def test_cohort_median_matches_acceptance_example() -> None:
    history = [sess(3600) for _ in range(10)]
    body = call([occupied(1, 45), occupied(2, 55)], history)
    t1, t2 = by_id(body, 1), by_id(body, 2)
    assert t1["remaining_seconds"] == 900
    assert t1["method"] == "cohort_median"
    assert t1["soon_free"] is False
    assert t1["cohort_size"] == 10
    assert t1["predicted_free_at"] == z(NOW + timedelta(seconds=900))
    assert t2["remaining_seconds"] == 300
    assert t2["soon_free"] is True
    assert body["next_free"] == {
        "table_id": 2,
        "predicted_free_at": z(NOW + timedelta(seconds=300)),
    }
    assert body["generated_at"] == z(NOW)


def test_median_of_cohort_not_mean() -> None:
    history = [sess(s) for s in (1800, 3600, 3600, 3600, 3600, 3600, 3600, 7200)]
    t = by_id(call([occupied(1, 30)], history), 1)
    assert t["remaining_seconds"] == 1800  # median 3600 - 1800 elapsed


def test_cohort_filters_by_bucket_day_type_and_hour() -> None:
    cohort = [sess(3600, guests=2, hour=13, dow=2) for _ in range(8)]
    noise = [
        sess(600, guests=4, hour=12, dow=1),  # other guest bucket
        sess(600, guests=2, hour=12, dow=6),  # weekend
        sess(600, guests=2, hour=18, dow=1),  # hour too far
    ] * 5
    t = by_id(call([occupied(1, 30)], cohort + noise), 1)
    assert t["cohort_size"] == 8
    assert t["remaining_seconds"] == 1800
    assert t["method"] == "cohort_median"


def test_hour_window_boundary_is_plus_minus_two() -> None:
    inside = [sess(3600, hour=14) for _ in range(8)]  # 12 + 2
    assert by_id(call([occupied(1, 0)], inside), 1)["cohort_size"] == 8
    # hour 15 is outside the window; widening drops the hour filter -> size 8 with widened cohort
    outside = [sess(3600, hour=15) for _ in range(8)]
    t = by_id(call([occupied(1, 0)], outside), 1)
    assert t["cohort_size"] == 8 and t["method"] == "cohort_median"


def test_cohort_expansion_drops_hour_then_day_type() -> None:
    narrow = [sess(1200, hour=12, dow=1) for _ in range(5)]  # < 8, would give 1200
    # drop hour filter: weekday sessions at other hours
    other_hours = [sess(3600, hour=20, dow=3) for _ in range(5)]
    t = by_id(call([occupied(1, 10)], narrow + other_hours), 1)
    # narrow (5) < 8 -> same day type: 10 sessions, median of 5x1200 + 5x3600 = 2400
    assert t["cohort_size"] == 10
    assert t["remaining_seconds"] == 2400 - 600

    # not enough weekday sessions either -> day type filter is dropped as well
    weekend = [sess(4200, hour=20, dow=7) for _ in range(6)]
    t = by_id(call([occupied(1, 10)], narrow + weekend), 1)
    assert t["cohort_size"] == 11
    assert t["remaining_seconds"] == 4200 - 600  # median of 5x1200 + 6x4200


def test_cohort_expansion_keeps_guest_bucket() -> None:
    history = [sess(1200, guests=6) for _ in range(20)]  # only 5+ bucket exists
    t = by_id(call([occupied(1, 10, guests=2)], history), 1)
    assert t["method"] == "default"
    assert t["remaining_seconds"] == 75 * 60 - 600


def test_default_value_with_empty_history() -> None:
    body = call([occupied(1, 0)], [])
    t = by_id(body, 1)
    assert t["method"] == "default"
    assert t["remaining_seconds"] == 4500
    assert t["cohort_size"] == 0
    assert t["soon_free"] is False


def test_default_value_when_cohort_smaller_than_eight() -> None:
    t = by_id(call([occupied(1, 15)], [sess(600) for _ in range(7)]), 1)
    assert t["method"] == "default"
    assert t["remaining_seconds"] == 4500 - 900


def test_overdue_with_few_longer_sessions_uses_600() -> None:
    history = [sess(3600) for _ in range(8)]
    t = by_id(call([occupied(1, 70)], history), 1)  # elapsed 4200 > typical, none longer
    assert t["remaining_seconds"] == 600
    assert t["soon_free"] is True


def test_overdue_uses_p25_of_remaining_among_longer_sessions() -> None:
    # typical (median) = 3000; elapsed 3600; longer sessions: 4000..8000 -> remaining 400..4400
    history = [sess(s) for s in (1000, 2000, 2500, 3000, 3000, 3000, 3000, 3000)]
    history += [sess(s) for s in (4000, 5000, 6000, 7000, 8000)]
    t = by_id(call([occupied(1, 60)], history), 1)
    # remaining of longer ones: 400, 1400, 2400, 3400, 4400 -> p25 = 1400
    assert t["remaining_seconds"] == 1400
    assert t["soon_free"] is False


def test_overdue_minimum_is_300() -> None:
    # longer sessions barely exceed elapsed -> p25 of remaining = 100 -> floored to 300
    history = [sess(3000) for _ in range(8)] + [sess(3700 + i) for i in range(5)]
    t = by_id(call([occupied(1, 60)], history), 1)
    assert t["remaining_seconds"] == 300


def test_soon_free_boundary_600_inclusive() -> None:
    history = [sess(3600) for _ in range(8)]
    at_600 = by_id(call([occupied(1, 50)], history), 1)  # 3600-3000 = 600
    assert at_600["remaining_seconds"] == 600 and at_600["soon_free"] is True
    at_601 = by_id(call([occupied(1, 49.983333333)], history), 1)  # 601 s remaining
    assert at_601["remaining_seconds"] == 601 and at_601["soon_free"] is False


def test_free_table_is_zero_and_not_soon_free() -> None:
    body = call([{"table_id": 5, "status": "free"}], [])
    t = by_id(body, 5)
    assert t["remaining_seconds"] == 0
    assert t["predicted_free_at"] == z(NOW)
    assert t["soon_free"] is False
    assert body["next_free"] is None


def test_cleaning_remaining() -> None:
    history = [sess(3600, cleaning=c) for c in (300, 300, 300, 600)]
    cleaning = {
        "table_id": 7,
        "status": "cleaning",
        "cleaning_started_at": z(NOW - timedelta(seconds=100)),
    }
    t = by_id(call([cleaning], history), 7)
    assert t["remaining_seconds"] == 200  # median 300 - 100
    assert t["method"] == "cohort_median"
    assert t["soon_free"] is True

    late = {**cleaning, "cleaning_started_at": z(NOW - timedelta(seconds=1000))}
    assert by_id(call([late], history), 7)["remaining_seconds"] == 60  # floor

    # too few cleaning samples -> default 300 s
    t = by_id(call([cleaning], [sess(3600, cleaning=900)]), 7)
    assert t["remaining_seconds"] == 200 and t["method"] == "default"


def test_unknown_and_reserved_have_no_forecast() -> None:
    body = call([{"table_id": 1, "status": "unknown"}, {"table_id": 2, "status": "reserved"}], [])
    for t in body["tables"]:
        assert t["remaining_seconds"] is None
        assert t["predicted_free_at"] is None
        assert t["soon_free"] is False
    assert body["next_free"] is None


def test_next_free_is_minimum_among_occupied_only() -> None:
    history = [sess(3600) for _ in range(8)]
    tables = [
        occupied(1, 10),
        occupied(2, 40, status="waiting"),
        occupied(3, 5, status="serving"),
        {"table_id": 4, "status": "free"},
        {"table_id": 5, "status": "cleaning", "cleaning_started_at": z(NOW)},
    ]
    body = call(tables, history)
    assert body["next_free"]["table_id"] == 2


def test_no_tables_and_future_seated_at() -> None:
    body = call([], [])
    assert body["tables"] == [] and body["next_free"] is None
    future = occupied(1, -5)  # seated_at in the future -> elapsed clamped to 0
    assert by_id(call([future], []), 1)["remaining_seconds"] == 4500


def test_deterministic() -> None:
    history = [sess(3000 + i * 60) for i in range(12)]
    tables = [occupied(1, 20), occupied(2, 70, guests=4)]
    assert call(tables, history) == call(tables, history)


@pytest.mark.parametrize(
    "payload",
    [
        {},
        {"now": "2026-11-16T12:00:00", "tables": []},  # naive datetime
        {"now": "2026-11-16T12:00:00Z", "tables": [{"table_id": 1, "status": "seated"}]},
        {"now": "2026-11-16T12:00:00Z", "tables": [{"table_id": 1, "status": "bogus"}]},
        {"now": "2026-11-16T12:00:00Z", "tables": [{"table_id": 1, "status": "cleaning"}]},
        {
            "now": "2026-11-16T12:00:00Z",
            "tables": [],
            "history": [{"service_seconds": -1, "guests_peak": 2, "seated_hour": 1, "dow": 1}],
        },
        {
            "now": "2026-11-16T12:00:00Z",
            "tables": [],
            "history": [{"service_seconds": 10, "guests_peak": 2, "seated_hour": 24, "dow": 1}],
        },
        {
            "now": "2026-11-16T12:00:00Z",
            "tables": [],
            "history": [{"service_seconds": 10, "guests_peak": 2, "seated_hour": 1, "dow": 0}],
        },
    ],
)
def test_table_release_invalid_input_422(payload: dict[str, Any]) -> None:
    r = TestClient(app).post("/forecast/table-release", headers=KEY, json=payload)
    assert r.status_code == 422


@pytest.mark.parametrize("path", ["/forecast/table-release", "/forecast/flow", "/reports/generate"])
def test_internal_key_required(path: str) -> None:
    c = TestClient(app)
    assert c.post(path, json={}).status_code == 401
    assert c.post(path, json={}, headers={"X-Internal-Key": "wrong"}).status_code == 401


# --------------------------------------------------------------------------- flow

FLOW_NOW = datetime(2026, 11, 16, 12, 30, 0, tzinfo=UTC)  # Monday


def flow_history(
    days: int, guests: int | None = 10, occupancy: float | None = 0.5, tz_shift: int = 0
) -> list[dict[str, Any]]:
    start = FLOW_NOW.replace(minute=0) - timedelta(days=days)
    out = []
    for i in range(days * 24):
        out.append(
            {
                "bucket_start": z(start + timedelta(hours=i)),
                "guests_in": guests,
                "occupancy": occupancy,
            }
        )
    return out


def call_flow(history: list[dict[str, Any]], tz: str = "UTC") -> dict[str, Any]:
    r = TestClient(app).post(
        "/forecast/flow", headers=KEY, json={"now": z(FLOW_NOW), "timezone": tz, "history": history}
    )
    assert r.status_code == 200, r.text
    body: dict[str, Any] = r.json()
    return body


def test_flow_shape_and_constant_history() -> None:
    body = call_flow(flow_history(56))
    hours = body["flow_next_hours"]
    assert len(hours) == 6
    assert [h["hour"] for h in hours] == [
        z(datetime(2026, 11, 16, 13 + i, 0, 0, tzinfo=UTC)) for i in range(6)
    ]
    for h in hours:
        assert set(h) == {"hour", "expected_occupancy", "expected_guests_in"}
        assert h["expected_guests_in"] == 10.0
        assert h["expected_occupancy"] == 0.5
    assert body["trend_k"] == 1.0
    assert body["reason"] is None
    assert body["generated_at"] == z(FLOW_NOW)


def test_flow_slot_average_uses_dow_and_hour_only() -> None:
    history = flow_history(56, guests=10)
    # Mondays 14:00 UTC in the last 8 weeks: 2 weeks with 40, the rest 10 -> mean of 8 = 17.5
    target = {z(datetime(2026, 11, 9, 14, tzinfo=UTC)), z(datetime(2026, 11, 2, 14, tzinfo=UTC))}
    for b in history:
        if b["bucket_start"] in target:
            b["guests_in"] = 40
    body = call_flow(history)
    h14 = next(h for h in body["flow_next_hours"] if h["hour"] == "2026-11-16T14:00:00Z")
    # 8 Mondays in the 56-day window; trend k stays inside clamp -> compute expected below
    k = body["trend_k"]
    assert h14["expected_guests_in"] == pytest.approx(17.5 * k, abs=0.06)
    h15 = next(h for h in body["flow_next_hours"] if h["hour"] == "2026-11-16T15:00:00Z")
    assert h15["expected_guests_in"] == pytest.approx(10 * k, abs=0.06)


def test_flow_trend_is_clamped() -> None:
    history = flow_history(56, guests=10)
    cutoff = FLOW_NOW.replace(minute=0) - timedelta(days=7)
    for b in history:
        if datetime.fromisoformat(b["bucket_start"].replace("Z", "+00:00")) >= cutoff:
            b["guests_in"] = 100  # last week 10x
    body = call_flow(history)
    assert body["trend_k"] == 1.3
    first = body["flow_next_hours"][0]
    assert first["expected_occupancy"] == pytest.approx(0.65)

    for b in history:
        if datetime.fromisoformat(b["bucket_start"].replace("Z", "+00:00")) >= cutoff:
            b["guests_in"] = 0
    assert call_flow(history)["trend_k"] == 0.7


def test_flow_trend_value_inside_clamp() -> None:
    history = flow_history(56, guests=10)
    cutoff = FLOW_NOW.replace(minute=0) - timedelta(days=7)
    for b in history:
        if datetime.fromisoformat(b["bucket_start"].replace("Z", "+00:00")) >= cutoff:
            b["guests_in"] = 11  # +10%
    assert call_flow(history)["trend_k"] == pytest.approx(1.1, abs=1e-4)


def test_flow_insufficient_history_returns_null() -> None:
    body = call_flow(flow_history(13))
    assert body["flow_next_hours"] is None
    assert body["trend_k"] is None
    assert body["reason"] == "insufficient_history"
    assert call_flow([])["flow_next_hours"] is None
    assert call_flow(flow_history(14))["flow_next_hours"] is not None


def test_flow_missing_slot_gives_nulls_and_timezone_is_used() -> None:
    # Only 14:00-local buckets exist; in Asia/Almaty (UTC+5) that is 09:00 UTC.
    history = []
    for d in range(1, 29):
        t = (FLOW_NOW - timedelta(days=d)).replace(hour=9, minute=0, second=0)
        history.append({"bucket_start": z(t), "guests_in": 7, "occupancy": 0.2})
    body = call_flow(history, tz="Asia/Almaty")
    # next hours in UTC 13..18 == local 18..23 -> no data
    assert all(h["expected_guests_in"] is None for h in body["flow_next_hours"])
    # same history interpreted in UTC: 09:00 UTC is not in 13..18 either
    # but local 14:00 is reached when now is earlier; check a request at 08:30 UTC
    r = TestClient(app).post(
        "/forecast/flow",
        headers=KEY,
        json={
            "now": z(datetime(2026, 11, 16, 8, 30, tzinfo=UTC)),
            "timezone": "Asia/Almaty",
            "history": history,
        },
    )
    first = r.json()["flow_next_hours"][0]
    assert first["hour"] == "2026-11-16T09:00:00Z"
    assert first["expected_guests_in"] == pytest.approx(7.0, abs=0.1)


def test_flow_ignores_incomplete_current_hour_and_old_data() -> None:
    history = flow_history(56, guests=10)
    history.append(
        {"bucket_start": z(FLOW_NOW.replace(minute=0)), "guests_in": 999, "occupancy": 1}
    )
    body = call_flow(history)
    assert body["flow_next_hours"][0]["expected_guests_in"] == 10.0


def test_flow_null_values_are_skipped() -> None:
    body = call_flow(flow_history(30, guests=None, occupancy=0.4))
    h = body["flow_next_hours"][0]
    assert h["expected_guests_in"] is None
    assert h["expected_occupancy"] == pytest.approx(0.4)


def test_flow_invalid_input_422() -> None:
    c = TestClient(app)
    base = {"now": z(FLOW_NOW), "timezone": "UTC", "history": []}
    assert (
        c.post("/forecast/flow", headers=KEY, json={**base, "timezone": "Mars/Base"}).status_code
        == 422
    )
    assert c.post("/forecast/flow", headers=KEY, json={"now": z(FLOW_NOW)}).status_code == 422
    bad = {**base, "history": [{"bucket_start": z(FLOW_NOW), "occupancy": 1.5}]}
    assert c.post("/forecast/flow", headers=KEY, json=bad).status_code == 422
