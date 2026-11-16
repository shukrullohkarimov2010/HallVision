"""Python twin of tools/load/k6-load.js (docs/08 section 8) for machines without k6.

Same traffic: each device posts 20 observations every 2 s and a heartbeat every 30 s; hall screens poll hall-state
every 5 s; analytics users open a report every 3 s. Prints p50/p95/p99 per request class, the error rate, and the
observation-latency histogram and queue gauges scraped from /metrics.

  python tools/load/load_test.py --api http://127.0.0.1:8080 --duration 120 [--metrics-token ...]
Needs httpx (edge/.venv has it).
"""

from __future__ import annotations

import argparse
import asyncio
import json
import random
import re
import time
import uuid
from dataclasses import dataclass, field
from datetime import UTC, datetime, timedelta
from pathlib import Path

import httpx


@dataclass
class Stats:
    samples: dict[str, list[float]] = field(default_factory=dict)
    errors: dict[str, int] = field(default_factory=dict)
    codes: dict[str, int] = field(default_factory=dict)
    total: int = 0

    def add(self, name: str, ms: float, ok: bool, code: str = "") -> None:
        self.samples.setdefault(name, []).append(ms)
        self.total += 1
        if not ok:
            self.errors[name] = self.errors.get(name, 0) + 1
            key = f"{name} {code}"
            self.codes[key] = self.codes.get(key, 0) + 1


def percentile(values: list[float], p: float) -> float:
    if not values:
        return 0.0
    ordered = sorted(values)
    k = (len(ordered) - 1) * p
    lo, hi = int(k), min(int(k) + 1, len(ordered) - 1)
    return ordered[lo] + (ordered[hi] - ordered[lo]) * (k - lo)


def iso(dt: datetime) -> str:
    return dt.astimezone(UTC).isoformat(timespec="milliseconds").replace("+00:00", "Z")


async def timed(stats: Stats, name: str, coro) -> httpx.Response | None:  # type: ignore[no-untyped-def]
    started = time.perf_counter()
    try:
        res: httpx.Response = await coro
        stats.add(name, (time.perf_counter() - started) * 1000, res.status_code == 200, str(res.status_code))
        return res
    except httpx.HTTPError:
        stats.add(name, (time.perf_counter() - started) * 1000, False, "transport")
        return None


async def device_loop(client: httpx.AsyncClient, d: dict, stats: Stats, until: float, churn: float) -> None:  # type: ignore[type-arg]
    headers = {"Authorization": f"Bearer {d['token']}", "Accept": "application/json"}
    tables = [(c["id"], t) for c in d["cameras"] for t in c["table_ids"]]
    await asyncio.sleep(random.uniform(0, 2))
    last_hb = 0.0
    state: dict[int, tuple[int, bool, int]] = {}
    started = time.monotonic()
    while time.monotonic() < until:
        tick = time.monotonic()
        now = datetime.now(UTC)
        items = []
        for i in range(20):
            cam, table = tables[i % len(tables)]
            st = state.get(table)
            if st is None or random.random() < churn:
                people = 0 if random.random() < 0.5 else random.randint(1, 4)
                st = state[table] = (people, people > 0 and random.random() < 0.5, 1 if random.random() < 0.05 else 0)
            people, tableware, staff = st
            items.append({
                "uuid": str(uuid.uuid4()), "camera_id": cam, "table_id": table,
                "occurred_at": iso(now - timedelta(milliseconds=2000 - i * 100)),
                "people_count": people, "staff_count": staff,
                "tableware": tableware, "confidence": 0.9, "occluded": False,
            })
        await timed(stats, "observations", client.post("/api/edge/v1/observations", json={"items": items}, headers=headers))
        if tick - last_hb >= 30:
            await timed(stats, "heartbeat", client.post("/api/edge/v1/heartbeat", headers=headers, json={
                "agent_version": "load", "uptime_sec": int(tick - started), "cpu_pct": 40, "mem_pct": 50, "outbox_size": 0,
                "cameras": [{"id": c["id"], "status": "online", "fps": 3} for c in d["cameras"]],
            }))
            last_hb = tick
        await asyncio.sleep(max(0.0, 2 - (time.monotonic() - tick)))


async def screen_loop(client: httpx.AsyncClient, c: dict, stats: Stats, until: float) -> None:  # type: ignore[type-arg]
    await asyncio.sleep(random.uniform(0, 5))
    while time.monotonic() < until:
        await timed(stats, "hall-state", client.get(f"/api/v1/venues/{c['venue']}/hall-state", headers=c["headers"]))
        await asyncio.sleep(5)


async def analytics_loop(client: httpx.AsyncClient, c: dict, stats: Stats, until: float) -> None:  # type: ignore[type-arg]
    await asyncio.sleep(random.uniform(0, 3))
    today = datetime.now(UTC).date()
    params = {"venue_id": c["venue"], "from": str(today - timedelta(days=29)), "to": str(today)}
    while time.monotonic() < until:
        path = random.choice(["occupancy", "turnover", "waiting", "flow", "hourly-profile"])
        await timed(stats, "analytics", client.get(f"/api/v1/analytics/{path}", params=params, headers=c["headers"]))
        await asyncio.sleep(3)


async def run(args: argparse.Namespace) -> int:
    devices = json.loads(Path(args.fixture).read_text(encoding="utf-8"))["devices"][: args.devices]
    bases = [b.strip() for b in args.api.split(",") if b.strip()]
    per = max(4, args.connections // len(bases))
    limits = httpx.Limits(max_connections=per, max_keepalive_connections=per)
    pool = [httpx.AsyncClient(base_url=b, timeout=30, limits=limits) for b in bases]
    try:
        clients = []
        for n, d in enumerate(devices):
            token = d.get("client_token")
            if not token:
                res = await pool[n % len(pool)].post("/api/v1/auth/login", json={"login": d["login"], "password": d["password"]}, headers={"Accept": "application/json"})
                res.raise_for_status()
                token = res.json()["data"]["token"]
            clients.append({"venue": d["venue_id"], "headers": {"Authorization": f"Bearer {token}", "X-Organization-Id": str(d["organization_id"]), "Accept": "application/json"}})

        stats = Stats()
        until = time.monotonic() + args.duration
        tasks = [device_loop(pool[n % len(pool)], d, stats, until, args.churn) for n, d in enumerate(devices)]
        tasks += [screen_loop(pool[i % len(pool)], clients[i % len(clients)], stats, until) for i in range(args.screens)]
        tasks += [analytics_loop(pool[i % len(pool)], clients[i % len(clients)], stats, until) for i in range(args.analytics)]
        started = time.monotonic()
        await asyncio.gather(*tasks)
        elapsed = time.monotonic() - started
        if args.drain:
            await asyncio.sleep(args.drain)  # let the queue workers finish before reading the latency histogram

        metrics = ""
        if args.metrics_token:
            try:
                res = await pool[0].get("/metrics", headers={"Authorization": f"Bearer {args.metrics_token}"}, timeout=120)
                metrics = res.text if res.status_code == 200 else f"/metrics -> {res.status_code}"
            except httpx.HTTPError as e:
                metrics = f"/metrics failed: {e!r}"
            if metrics.startswith("/metrics"):
                print(metrics)
    finally:
        for c in pool:
            await c.aclose()

    print(f"devices={len(devices)} screens={args.screens} analytics={args.analytics} duration={elapsed:.0f}s requests={stats.total} rps={stats.total / elapsed:.1f}")
    print(f"{'class':<14}{'count':>8}{'p50 ms':>10}{'p95 ms':>10}{'p99 ms':>10}{'errors':>8}")
    for name, values in stats.samples.items():
        print(f"{name:<14}{len(values):>8}{percentile(values, .5):>10.1f}{percentile(values, .95):>10.1f}{percentile(values, .99):>10.1f}{stats.errors.get(name, 0):>8}")
    error_rate = sum(stats.errors.values()) / max(1, stats.total)
    print(f"error rate: {error_rate:.4%}" + (f" {stats.codes}" if stats.codes else ""))
    buckets: list[tuple[float, int]] = []
    for line in metrics.splitlines():
        if re.match(r"hv_(observation_latency_seconds_(bucket|count|sum)|queue_)", line):
            print(line)
        m = re.match(r'hv_observation_latency_seconds_bucket\{le="([0-9.]+)"\} (\d+)', line)
        if m:
            buckets.append((float(m.group(1)), int(m.group(2))))
    count = next((int(x) for x in re.findall(r"hv_observation_latency_seconds_count (\d+)", metrics)), 0)
    if count:
        bound = next((le for le, n in buckets if n >= 0.95 * count), float("inf"))
        print(f"observation -> state p95 <= {bound} s ({count} observations)")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--api", default="http://127.0.0.1:8080", help="base URL, or several separated by commas (round-robin)")
    parser.add_argument("--fixture", default=str(Path(__file__).with_name("fixture.json")))
    parser.add_argument("--devices", type=int, default=50)
    parser.add_argument("--screens", type=int, default=100)
    parser.add_argument("--analytics", type=int, default=20)
    parser.add_argument("--duration", type=int, default=120, help="seconds")
    parser.add_argument("--churn", type=float, default=0.01, help="probability that a table changes state between two of its observations (0.5 = every table flaps)")
    parser.add_argument("--connections", type=int, default=64)
    parser.add_argument("--metrics-token", default=None)
    parser.add_argument("--drain", type=int, default=0, help="seconds to wait for queues before scraping /metrics")
    return asyncio.run(run(parser.parse_args()))


if __name__ == "__main__":
    raise SystemExit(main())
