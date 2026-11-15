from __future__ import annotations

import datetime as dt
import json
import sys
from pathlib import Path

import cv2
import httpx
import pytest
import yaml

HERE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(HERE))

import itertools

import make_test_video
from sim_events import ScenarioClock, Simulator, Step, TableState, iso, parse_steps, random_steps


def fake_backend(captured: list[tuple[str, dict]]) -> httpx.MockTransport:
    """A tiny backend: config with two cameras, login, a page of tables, and accepting endpoints."""

    def handler(request: httpx.Request) -> httpx.Response:
        path = request.url.path
        body = json.loads(request.content) if request.content else {}
        captured.append((path, body))
        if path == "/api/edge/v1/config":
            return httpx.Response(
                200,
                json={
                    "data": {
                        "cameras": [
                            {
                                "id": 11,
                                "rois": [{"table_id": 1}, {"table_id": 2}],
                                "areas": [{"id": 4, "type": "entrance_line"}, {"id": 5, "type": "queue_area"}],
                            },
                            {"id": 12, "rois": [{"table_id": 3}], "areas": []},
                        ]
                    }
                },
            )
        if path == "/api/v1/auth/login":
            return httpx.Response(200, json={"data": {"token": "user-token", "organizations": [{"id": 7}]}})
        if path == "/api/v1/venues/1/tables":
            assert request.headers["X-Organization-Id"] == "7"
            return httpx.Response(
                200, json={"data": [{"id": 1, "number": "T01"}, {"id": 2, "number": "T02"}, {"id": 3, "number": "T09"}], "meta": {"last_page": 1}}
            )
        if path == "/api/edge/v1/observations":
            return httpx.Response(200, json={"data": {"accepted": len(body["items"]), "duplicates": 0, "rejected": []}})
        if path in ("/api/edge/v1/flow", "/api/edge/v1/heartbeat"):
            return httpx.Response(200, json={"data": {}})
        return httpx.Response(404, json={"error": {"code": "not_found"}})

    return httpx.MockTransport(handler)


def make_sim(captured: list) -> Simulator:
    client = httpx.Client(transport=fake_backend(captured))
    sim = Simulator({}, "http://hv.test", "hv_demo_token", client)
    sim.load_config()
    sim.load_tables("owner@demo.test", "Password123!", 1)
    return sim


class FakeTime:
    def __init__(self, start: float) -> None:
        self.t = start

    def now(self) -> float:
        return self.t

    def sleep(self, seconds: float) -> None:
        self.t += seconds


def test_parse_steps_sorts_and_validates() -> None:
    steps = parse_steps([{"at": 30, "table": "T02", "people": 3, "tableware": True}, {"at": 0, "table": "T02", "people": 3}])
    assert [s.at for s in steps] == [0.0, 30.0]
    assert steps[1].tableware is True and steps[0].tableware is None
    with pytest.raises(ValueError):
        parse_steps([{"at": 0, "table": "T01", "people": 1, "staff": 2}])


def test_clock_replays_history_fast_and_never_runs_ahead_of_real_time() -> None:
    clock = ScenarioClock(real_start=1000.0, start_offset=280, speed=20)
    assert clock.scenario_time(1000.0) == 0
    assert clock.scenario_time(1010.0) == 200  # 10 s real = 200 s of history
    assert clock.scenario_time(1014.0) == 280  # caught up with now
    assert clock.scenario_time(1100.0) == 380  # from here real time
    for real in (1000.0, 1007.0, 1014.0, 1500.0):  # occurred_at is never in the future
        assert clock.occurred_at(clock.scenario_time(real)).timestamp() <= real + 1e-6
    assert ScenarioClock(0, 0, 50).scenario_time(10) == 10  # no offset: speed has no effect


def test_iso_has_milliseconds_and_z() -> None:
    assert iso(dt.datetime(2026, 11, 15, 14, 0, 1, 234000, tzinfo=dt.UTC)) == "2026-11-15T14:00:01.234Z"


def test_random_flow_is_deterministic_and_keeps_tables_exclusive() -> None:
    cfg = {"arrivals_per_hour": 40, "stay_min": [20, 40], "wait_min": [1, 5], "seed": 7}
    a, flow_a = random_steps(["T01", "T02", "T03"], cfg, 7200)
    b, _ = random_steps(["T01", "T02", "T03"], cfg, 7200)
    assert a == b and len(a) > 0
    assert sum(g for _, g, _ in flow_a) == sum(g for _, _, g in flow_a)  # everyone who came in also left
    by_table: dict[str, list[Step]] = {}
    for s in a:
        by_table.setdefault(s.table, []).append(s)
    for steps in by_table.values():
        for prev, nxt in itertools.pairwise(steps):
            assert prev.at <= nxt.at
        assert all(s.staff <= s.people for s in steps)


def test_loads_mapping_from_config_and_client_api() -> None:
    sim = make_sim([])
    assert sim.table_ids == {"T01": 1, "T02": 2, "T09": 3}
    assert sim.table_camera == {1: 11, 2: 11, 3: 12}
    assert sim.entrance == (11, 4)


def test_run_sends_observations_every_10_s_flow_and_heartbeats() -> None:
    captured: list[tuple[str, dict]] = []
    sim = make_sim(captured)
    ft = FakeTime(1_763_215_200.0)
    clock = ScenarioClock(ft.now(), start_offset=60, speed=10)
    steps = parse_steps([{"at": 0, "table": "T02", "people": 3, "tableware": False}, {"at": 40, "table": "T02", "people": 0, "tableware": True}])

    stats = sim.run(steps, [(5.0, 3, 0), (40.0, 0, 3)], 120, clock, now=ft.now, sleep=ft.sleep)

    obs = [item for path, body in captured if path == "/api/edge/v1/observations" for item in body["items"]]
    t02 = [o for o in obs if o["table_id"] == 2]
    assert len(t02) == 13  # t = 0, 10, ..., 120
    assert [o["people_count"] for o in t02[:5]] == [3, 3, 3, 3, 0]
    assert {o["camera_id"] for o in obs} == {11, 12}
    times = [dt.datetime.fromisoformat(o["occurred_at"]).timestamp() for o in t02]
    assert all(b - a == pytest.approx(10) for a, b in itertools.pairwise(times))
    assert times[0] == pytest.approx(1_763_215_200.0 - 60)  # scenario second 0 is 60 s before the start
    assert stats["observations"] == len(obs) and stats["rejected"] == 0

    flow = [body["items"][0] for path, body in captured if path == "/api/edge/v1/flow"]
    # Both events fall into the first minute: the bucket is re-sent with the running totals (the backend overwrites).
    assert [(f["in"], f["out"]) for f in flow] == [(3, 0), (3, 3)]
    assert flow[0]["camera_id"] == 11 and flow[0]["area_id"] == 4
    assert stats["heartbeats"] >= 2


def test_backend_errors_stop_the_run_with_the_reason() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(403, json={"error": {"code": "device_not_activated", "details": {"reason": "subscription"}}})

    sim = Simulator({}, "http://hv.test", "bad", httpx.Client(transport=httpx.MockTransport(handler)))
    with pytest.raises(SystemExit, match="device_not_activated subscription"):
        sim.load_config()


def test_state_values_are_sent_as_is() -> None:
    sim = make_sim([])
    items = sim.observations({"T01": TableState(4, 1, None), "T99": TableState(1, 0, True)}, dt.datetime(2026, 11, 15, tzinfo=dt.UTC))
    assert len(items) == 1  # unknown tables are skipped
    assert items[0] | {"uuid": "x"} == {
        "uuid": "x",
        "camera_id": 11,
        "table_id": 1,
        "occurred_at": "2026-11-15T00:00:00.000Z",
        "people_count": 4,
        "staff_count": 1,
        "tableware": None,
        "confidence": 0.9,
        "occluded": False,
    }


def test_scenarios_parse() -> None:
    for path in (HERE / "scenarios").glob("*.yaml"):
        data = yaml.safe_load(path.read_text(encoding="utf-8"))
        assert parse_steps(data["steps"]) and data["device_token"] == "hv_demo_token"


def test_make_test_video_writes_a_playable_file(tmp_path: Path) -> None:
    out = tmp_path / "hall.mp4"
    steps = parse_steps([{"at": 0, "table": "T02", "people": 3, "tableware": True}, {"at": 2, "table": "T02", "people": 4, "staff": 1}])

    frames = make_test_video.write_video(out, steps, seconds=4, fps=3)

    cap = cv2.VideoCapture(str(out))
    count = 0
    while cap.read()[0]:
        count += 1
    cap.release()
    assert frames == 12 and count == 12
    still = make_test_video.render(steps, 3.0)
    x0, y0, x1, y1 = make_test_video.roi("T02")
    region = still[int(y0 * 540) : int(y1 * 540), int(x0 * 960) : int(x1 * 960)]
    assert (region == [200, 90, 30]).all(axis=2).any()  # the waiter's blue uniform is inside the T02 ROI
