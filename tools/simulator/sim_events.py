#!/usr/bin/env python3
"""HallVision cloud event simulator (docs/04-cv-edge.md section 12).

Pretends to be an edge device without video: it reads a YAML scenario and sends `/observations`, `/flow` and
`/heartbeat` to the backend with the device token, so the hall map, alerts and analytics come alive.

Time model. The backend measures every threshold on `occurred_at`, and refuses observations from the future.
Scenario time therefore never runs ahead of the real clock:

    scenario_time(elapsed) = min(elapsed * speed, start_offset + elapsed)
    occurred_at            = real_start - start_offset + scenario_time

With `start_offset` > 0 the first part of the scenario is history that is played `speed` times faster until it
catches up with "now"; from then on it runs in real time, so alerts are live. With `start_offset: 0` speed has no
effect (everything happens in real time).

Usage:  python sim_events.py scenarios/lunch_rush.yaml [--api http://localhost:8000] [--token hv_demo_token]
        [--login owner@demo.test --password Password123!] [--duration 600] [--dry-run]
"""

from __future__ import annotations

import argparse
import dataclasses
import datetime as dt
import random
import sys
import time
import uuid
from collections.abc import Iterable
from pathlib import Path
from typing import Any

import httpx
import yaml

OBS_INTERVAL_SEC = 10.0  # the edge agent sends a heartbeat observation per table every 10 s (obs_heartbeat_sec)
HEARTBEAT_EVERY_SEC = 30.0
BATCH = 200


@dataclasses.dataclass(frozen=True)
class Step:
    at: float
    table: str
    people: int
    staff: int = 0
    tableware: bool | None = None


@dataclasses.dataclass
class TableState:
    people: int = 0
    staff: int = 0
    tableware: bool | None = False


class ScenarioClock:
    """Maps real time to scenario time (see the module docstring)."""

    def __init__(self, real_start: float, start_offset: float, speed: float) -> None:
        self.real_start = real_start
        self.start_offset = max(0.0, start_offset)
        self.speed = max(1.0, speed)

    def scenario_time(self, real_now: float) -> float:
        elapsed = max(0.0, real_now - self.real_start)
        return min(elapsed * self.speed, self.start_offset + elapsed)

    def occurred_at(self, scenario_t: float) -> dt.datetime:
        return dt.datetime.fromtimestamp(self.real_start - self.start_offset + scenario_t, tz=dt.UTC)


def iso(moment: dt.datetime) -> str:
    return moment.astimezone(dt.UTC).strftime("%Y-%m-%dT%H:%M:%S.") + f"{moment.microsecond // 1000:03d}Z"


def parse_steps(raw: Iterable[dict[str, Any]]) -> list[Step]:
    steps = [
        Step(
            at=float(s["at"]),
            table=str(s["table"]),
            people=int(s.get("people", 0)),
            staff=int(s.get("staff", 0)),
            tableware=s.get("tableware"),
        )
        for s in raw
    ]
    for s in steps:
        if s.staff > s.people:
            raise ValueError(f"step at {s.at}: staff ({s.staff}) cannot exceed people ({s.people})")
    return sorted(steps, key=lambda s: s.at)


def random_steps(tables: list[str], cfg: dict[str, Any], duration: float) -> tuple[list[Step], list[tuple[float, int, int]]]:
    """A random flow of guests: (steps, [(time, guests_in, guests_out)]) for `duration` seconds of scenario time.

    Each visit: guests sit (dishes appear after a minute), a waiter comes after `wait_min`, they stay `stay_min`,
    leave the dishes, the table is cleared 3 minutes later. A table takes a new visit only once it is clean.
    """
    rng = random.Random(int(cfg.get("seed", 42)))
    names = tables if cfg.get("tables", "all") == "all" else [str(t) for t in cfg["tables"]]
    per_hour = float(cfg.get("arrivals_per_hour", 20))
    stay_lo, stay_hi = (float(x) * 60 for x in cfg.get("stay_min", [30, 90]))
    wait_lo, wait_hi = (float(x) * 60 for x in cfg.get("wait_min", [1, 8]))
    free_at = dict.fromkeys(names, 0.0)
    steps: list[Step] = []
    flow: list[tuple[float, int, int]] = []

    t = 0.0
    while per_hour > 0:
        t += rng.expovariate(per_hour / 3600.0)
        if t >= duration:
            break
        candidates = [n for n in names if free_at[n] <= t]
        if not candidates:
            continue
        table = rng.choice(candidates)
        guests = rng.randint(1, 4)
        wait = rng.uniform(wait_lo, wait_hi)
        stay = rng.uniform(max(stay_lo, wait + 120), max(stay_hi, wait + 180))
        steps += [
            Step(t, table, guests, 0, False),
            Step(t + 60, table, guests, 0, True),
            Step(t + wait, table, guests + 1, 1, True),  # the waiter is at the table
            Step(t + wait + 60, table, guests, 0, True),
            Step(t + stay, table, 0, 0, True),  # guests left, dishes stay -> cleaning
            Step(t + stay + 180, table, 0, 0, False),  # cleared -> free
        ]
        flow += [(t, guests, 0), (t + stay, 0, guests)]
        free_at[table] = t + stay + 210
    return sorted(steps, key=lambda s: s.at), flow


class Simulator:
    def __init__(self, scenario: dict[str, Any], api: str, token: str, client: httpx.Client, dry_run: bool = False) -> None:
        self.scenario = scenario
        self.api = api.rstrip("/")
        self.client = client
        self.dry_run = dry_run
        self.edge_headers = {"Authorization": f"Bearer {token}", "Accept": "application/json"}
        self.table_ids: dict[str, int] = {}
        self.table_camera: dict[int, int] = {}
        self.entrance: tuple[int, int] | None = None  # (camera_id, area_id)
        self.venue_id: int | None = None  # the demo device's venue, from its config
        self.sent = {"observations": 0, "rejected": 0, "flow": 0, "heartbeats": 0}

    # ---- setup -------------------------------------------------------------------------------------------------
    def load_config(self) -> None:
        """Which camera watches which table, and where the entrance line is (GET /edge/v1/config)."""
        res = self.client.get(f"{self.api}/api/edge/v1/config", headers=self.edge_headers)
        self._check(res)
        data = res.json()["data"]
        if data.get("venue"):
            self.venue_id = int(data["venue"]["id"])
        for camera in data["cameras"]:
            for roi in camera["rois"]:
                self.table_camera.setdefault(int(roi["table_id"]), int(camera["id"]))
            for area in camera["areas"]:
                if area["type"] == "entrance_line" and self.entrance is None:
                    self.entrance = (int(camera["id"]), int(area["id"]))

    def load_tables(self, login: str, password: str, venue_id: int) -> None:
        """Table numbers -> ids through the client API (the edge config only knows ids)."""
        res = self.client.post(f"{self.api}/api/v1/auth/login", json={"login": login, "password": password}, headers={"Accept": "application/json"})
        self._check(res)
        body = res.json()["data"]
        headers = {"Authorization": f"Bearer {body['token']}", "Accept": "application/json"}
        if body.get("organizations"):
            headers["X-Organization-Id"] = str(body["organizations"][0]["id"])
        page = 1
        while True:
            res = self.client.get(f"{self.api}/api/v1/venues/{venue_id}/tables", params={"per_page": 100, "page": page}, headers=headers)
            self._check(res)
            payload = res.json()
            for t in payload["data"]:
                self.table_ids[str(t["number"])] = int(t["id"])
            if page >= int(payload["meta"]["last_page"]):
                break
            page += 1

    # ---- sending ------------------------------------------------------------------------------------------------
    def observations(self, states: dict[str, TableState], at: dt.datetime) -> list[dict[str, Any]]:
        items = []
        for number, state in states.items():
            table_id = self.table_ids.get(number)
            camera_id = self.table_camera.get(table_id) if table_id else None
            if table_id is None or camera_id is None:
                continue
            items.append(
                {
                    "uuid": str(uuid.uuid4()),
                    "camera_id": camera_id,
                    "table_id": table_id,
                    "occurred_at": iso(at),
                    "people_count": state.people,
                    "staff_count": state.staff,
                    "tableware": state.tableware,
                    "confidence": 0.9,
                    "occluded": False,
                }
            )
        return items

    def send_observations(self, items: list[dict[str, Any]]) -> None:
        for i in range(0, len(items), BATCH):
            chunk = items[i : i + BATCH]
            if self.dry_run:
                self.sent["observations"] += len(chunk)
                continue
            res = self._post("/api/edge/v1/observations", {"items": chunk})
            data = res.json()["data"]
            self.sent["observations"] += int(data["accepted"])
            self.sent["rejected"] += len(data["rejected"])

    def send_flow(self, bucket: dt.datetime, guests_in: int, guests_out: int) -> None:
        if self.entrance is None:
            return
        camera_id, area_id = self.entrance
        item = {
            "camera_id": camera_id,
            "area_id": area_id,
            "bucket_start": iso(bucket),
            "in": guests_in,
            "out": guests_out,
            "present_avg": None,
            "present_max": None,
            "queue_avg": None,
            "queue_max": None,
        }
        if not self.dry_run:
            self._post("/api/edge/v1/flow", {"items": [item]})
        self.sent["flow"] += 1

    def heartbeat(self) -> None:
        if not self.dry_run:
            cameras = [
                {"id": cid, "status": "online", "fps": 3.0, "last_frame_at": iso(dt.datetime.now(dt.UTC)), "latency_ms": 120}
                for cid in sorted(set(self.table_camera.values()))
            ]
            self._post(
                "/api/edge/v1/heartbeat",
                {
                    "agent_version": "sim-1.0",
                    "model_version": "sim",
                    "uptime_sec": 0,
                    "cpu_pct": 10.0,
                    "mem_pct": 20.0,
                    "outbox_size": 0,
                    "clock_skew_ms": 0,
                    "cameras": cameras,
                },
            )
        self.sent["heartbeats"] += 1

    def _post(self, path: str, body: dict[str, Any]) -> httpx.Response:
        for _attempt in range(5):
            res = self.client.post(f"{self.api}{path}", json=body, headers=self.edge_headers)
            if res.status_code == 429:
                time.sleep(float(res.headers.get("Retry-After", "2")))
                continue
            self._check(res)
            return res
        raise SystemExit(f"{path}: still rate limited after 5 attempts")

    @staticmethod
    def _check(res: httpx.Response) -> None:
        if res.status_code >= 400:
            try:
                err = res.json().get("error", {})
            except ValueError:
                err = {}
            reason = (err.get("details") or {}).get("reason") if isinstance(err.get("details"), dict) else None
            raise SystemExit(f"{res.request.method} {res.request.url.path}: HTTP {res.status_code} {err.get('code', '')} {reason or ''}".rstrip())

    # ---- main loop -------------------------------------------------------------------------------------------------
    def run(
        self,
        steps: list[Step],
        flow: list[tuple[float, int, int]],
        duration: float,
        clock: ScenarioClock,
        now: Any = time.time,
        sleep: Any = time.sleep,
    ) -> dict[str, int]:
        states: dict[str, TableState] = {n: TableState() for n in self.table_ids}
        pending = list(steps)
        pending_flow = sorted(flow)
        next_obs = 0.0
        flow_minute: dict[int, list[int]] = {}
        next_heartbeat = 0.0

        while True:
            real = now()
            sc = min(clock.scenario_time(real), duration)
            batch: list[dict[str, Any]] = []
            while next_obs <= sc:
                while pending and pending[0].at <= next_obs:
                    s = pending.pop(0)
                    states.setdefault(s.table, TableState())
                    states[s.table] = TableState(s.people, s.staff, s.tableware)
                batch += self.observations(states, clock.occurred_at(next_obs))
                next_obs += OBS_INTERVAL_SEC
            if batch:
                self.send_observations(batch)

            while pending_flow and pending_flow[0][0] <= sc:
                t, g_in, g_out = pending_flow.pop(0)
                minute = int(t // 60)
                bucket = flow_minute.setdefault(minute, [0, 0])
                bucket[0] += g_in
                bucket[1] += g_out
                self.send_flow(clock.occurred_at(minute * 60.0), bucket[0], bucket[1])

            if real >= next_heartbeat:
                self.heartbeat()
                next_heartbeat = real + HEARTBEAT_EVERY_SEC

            if sc >= duration:
                return self.sent
            sleep(0.5)


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description="HallVision event simulator")
    p.add_argument("scenario", nargs="?", default=str(Path(__file__).with_name("scenarios") / "lunch_rush.yaml"))
    p.add_argument("--api", default=None, help="backend base URL (default: scenario api or http://localhost:8000)")
    p.add_argument("--token", default=None, help="device token (default: scenario device_token or hv_demo_token)")
    p.add_argument("--login", default=None)
    p.add_argument("--password", default=None)
    p.add_argument("--duration", type=float, default=None, help="scenario seconds to play (default: last step + 10 min)")
    p.add_argument("--dry-run", action="store_true", help="build everything, send nothing")
    args = p.parse_args(argv)

    scenario = yaml.safe_load(Path(args.scenario).read_text(encoding="utf-8")) or {}
    api = args.api or scenario.get("api") or "http://localhost:8000"
    token = args.token or scenario.get("device_token") or "hv_demo_token"
    steps = parse_steps(scenario.get("steps") or [])

    with httpx.Client(timeout=15) as client:
        sim = Simulator(scenario, api, token, client, dry_run=args.dry_run)
        sim.load_config()
        sim.load_tables(
            args.login or scenario.get("login", "owner@demo.test"),
            args.password or scenario.get("password", "Password123!"),
            int(scenario.get("venue_id") or sim.venue_id or 1),
        )
        horizon = args.duration or float(scenario.get("duration") or ((steps[-1].at if steps else 0) + 600))
        flow: list[tuple[float, int, int]] = []
        if scenario.get("random"):
            extra, flow = random_steps(sorted(sim.table_ids), scenario["random"], horizon)
            steps = sorted(steps + extra, key=lambda s: s.at)
        clock = ScenarioClock(time.time(), float(scenario.get("start_offset", 0)), float(scenario.get("speed", 1)))
        print(
            f"tables={len(sim.table_ids)} cameras={len(set(sim.table_camera.values()))} steps={len(steps)} "
            f"duration={horizon:.0f}s offset={clock.start_offset:.0f}s speed={clock.speed:g}",
            flush=True,
        )
        stats = sim.run(steps, flow, horizon, clock)
    print(" ".join(f"{k}={v}" for k, v in stats.items()))
    return 0


if __name__ == "__main__":
    sys.exit(main())
