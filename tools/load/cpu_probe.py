"""Sequential requests against one server process, used by cpu_per_request.ps1 to measure CPU time and latency per request
class without contention between requests (one client, one worker). Prints wall-clock p50/p95 per class; the CPU time
of the server process is measured by the caller.

  python tools/load/cpu_probe.py --api http://127.0.0.1:8291 --fixture tools/load/fixture.json --n 100 --kind observations
"""

from __future__ import annotations

import argparse
import json
import statistics
import time
import uuid
from datetime import UTC, datetime, timedelta
from pathlib import Path

import httpx


def iso(dt: datetime) -> str:
    return dt.astimezone(UTC).isoformat(timespec="milliseconds").replace("+00:00", "Z")


def main() -> int:
    p = argparse.ArgumentParser()
    p.add_argument("--api", required=True)
    p.add_argument("--fixture", required=True)
    p.add_argument("--n", type=int, default=100)
    p.add_argument("--kind", choices=["up", "observations", "heartbeat", "hall-state"], required=True)
    a = p.parse_args()
    d = json.loads(Path(a.fixture).read_text(encoding="utf-8"))["devices"][0]
    tables = [(c["id"], t) for c in d["cameras"] for t in c["table_ids"]]
    dev = {"Authorization": f"Bearer {d['token']}", "Accept": "application/json"}
    ms: list[float] = []
    with httpx.Client(base_url=a.api, timeout=60) as client:
        client.get("/up")  # warm-up (opcache, first connection)
        usr: dict[str, str] = {}
        if a.kind == "hall-state":
            res = client.post("/api/v1/auth/login", json={"login": d["login"], "password": d["password"]}, headers={"Accept": "application/json"})
            res.raise_for_status()
            usr = {"Authorization": f"Bearer {res.json()['data']['token']}", "X-Organization-Id": str(d["organization_id"]), "Accept": "application/json"}
        for _ in range(a.n):
            now = datetime.now(UTC)
            started = time.perf_counter()
            if a.kind == "up":
                r = client.get("/up")
            elif a.kind == "observations":
                items = [
                    {"uuid": str(uuid.uuid4()), "camera_id": tables[i % 6][0], "table_id": tables[i % 6][1], "occurred_at": iso(now - timedelta(milliseconds=2000 - i * 100)),
                     "people_count": 0, "staff_count": 0, "tableware": False, "confidence": 0.9, "occluded": False}
                    for i in range(20)
                ]
                r = client.post("/api/edge/v1/observations", json={"items": items}, headers=dev)
            elif a.kind == "heartbeat":
                r = client.post("/api/edge/v1/heartbeat", headers=dev, json={"agent_version": "probe", "uptime_sec": 1, "cpu_pct": 1, "mem_pct": 1, "outbox_size": 0, "cameras": [{"id": c["id"], "status": "online", "fps": 3} for c in d["cameras"]]})
            else:
                r = client.get(f"/api/v1/venues/{d['venue_id']}/hall-state", headers=usr)
            ms.append((time.perf_counter() - started) * 1000)
            if r.status_code != 200:
                print("status", r.status_code, r.text[:200])
                return 1
    ms.sort()
    print(f"{a.kind}: n={len(ms)} wall p50 {statistics.median(ms):.1f} ms p95 {ms[int(0.95 * (len(ms) - 1))]:.1f} ms")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
