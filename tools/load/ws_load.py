"""WebSocket load client for HallVision (docs/08 section 8: 100 simultaneous WS clients, p95 observation -> TableUpdated <= 3 s).

What it does
  1. logs in as the demo owner through the REST API and reads the venue, its tables and the demo device config;
  2. opens N Pusher-protocol connections to Reverb, authorizes `private-org.{org}.venue.{venue}.tables` for each one
     through POST /broadcasting/auth (Sanctum bearer) and subscribes;
  3. a driver sends observation batches with the demo device token (works only with APP_ENV=local) that make a table
     change state (free -> seated -> cleaning -> free, three transitions per table cycle, one batch each);
  4. every client records when it receives `TableUpdated`; latency = receive time - the moment the POST with the batch
     was started (same machine, same clock).

The load is closed-loop per table: the next batch for a table is sent only after the previous transition reached
at least one client (or timed out), so the n-th event of a table is matched to the n-th request unambiguously. The
global send rate is `--rate` events per second.

Observation timestamps are synthetic: the timeline of every table starts in the past and advances by the time the state
machine needs (seat 21 s, leave 61 s, clean 31 s of observed time), so the run is fast. Most batches are therefore
older than the 120 s "live" window and raise no alerts or pushes (docs/06); the table transitions and the broadcasts
are the same.

  python tools/load/ws_load.py --api http://127.0.0.1:8101,http://127.0.0.1:8102 --ws 127.0.0.1:8092 --app-key KEY \
      --clients 100 --rate 2 --duration 120

Needs `websockets` and `httpx` (a throwaway venv, not a project dependency).
"""

from __future__ import annotations

import argparse
import asyncio
import itertools
import json
import statistics
import sys
import time
import uuid
from dataclasses import dataclass, field
from datetime import UTC, datetime, timedelta

import httpx
import websockets

# observed seconds consumed by the three steps of one table cycle (seat_confirm 20, leave_confirm 60, free_confirm 30 + 1)
STEP_SPAN = (21, 61, 31)
STEP_STATUS = ("seated", "cleaning", "free")


def iso(dt: datetime) -> str:
    return dt.astimezone(UTC).isoformat(timespec="milliseconds").replace("+00:00", "Z")


def pct(values: list[float], p: float) -> float:
    if not values:
        return float("nan")
    ordered = sorted(values)
    k = (len(ordered) - 1) * p
    lo = int(k)
    hi = min(lo + 1, len(ordered) - 1)
    return ordered[lo] + (ordered[hi] - ordered[lo]) * (k - lo)


@dataclass
class Record:
    """One observation batch that must produce one TableUpdated."""

    table_id: int
    status: str  # expected status in the event
    sent: float  # time.time() just before the POST
    posted: float = 0.0  # time.time() when the POST returned
    first: float = 0.0  # first receipt by any client
    received: dict[int, float] = field(default_factory=dict)  # client -> receive time


class Client:
    def __init__(self, idx: int) -> None:
        self.idx = idx
        self.ws: websockets.ClientConnection | None = None
        self.next_idx: dict[int, int] = {}  # table_id -> index into that table's record list
        self.messages = 0
        self.unmatched = 0
        self.connected_at = 0.0
        self.closed = False
        self.close_reason = ""


class Load:
    def __init__(self, args: argparse.Namespace) -> None:
        self.args = args
        self.apis = [u.rstrip("/") for u in args.api.split(",")]
        self._rr = itertools.cycle(self.apis)
        self.records: dict[int, list[Record]] = {}  # table_id -> records in send order
        self.clients: list[Client] = []
        self.http: httpx.AsyncClient | None = None
        self.waiters: dict[int, asyncio.Event] = {}  # table_id -> set on first receipt of its in-flight record
        self.channel = ""
        self.errors: dict[str, int] = {}
        self.connect_ms: list[float] = []

    def api(self) -> str:
        return next(self._rr)

    def err(self, key: str) -> None:
        self.errors[key] = self.errors.get(key, 0) + 1

    # ---- setup ---------------------------------------------------------------------------------------------------
    async def setup(self) -> None:
        a = self.args
        assert self.http is not None
        h = {"Accept": "application/json"}
        r = await self.http.post(f"{self.apis[0]}/api/v1/auth/login", json={"login": a.login, "password": a.password}, headers=h)
        r.raise_for_status()
        body = r.json()["data"]
        self.token = body["token"]
        self.org_id = int(body["organizations"][0]["id"])
        self.user_headers = {"Authorization": f"Bearer {self.token}", "Accept": "application/json", "X-Organization-Id": str(self.org_id)}
        r = await self.http.get(f"{self.apis[0]}/api/v1/venues", headers=self.user_headers)
        r.raise_for_status()
        self.venue_id = int(r.json()["data"][0]["id"])
        self.channel = f"private-org.{self.org_id}.venue.{self.venue_id}.tables"
        r = await self.http.get(f"{self.apis[0]}/api/v1/venues/{self.venue_id}/tables", params={"per_page": 100}, headers=self.user_headers)
        r.raise_for_status()
        tables = {int(t["id"]): t for t in r.json()["data"] if t.get("is_active", True)}
        edge_headers = {"Authorization": f"Bearer {a.device_token}", "Accept": "application/json"}
        r = await self.http.get(f"{self.apis[0]}/api/edge/v1/config", headers=edge_headers)
        r.raise_for_status()
        self.edge_headers = edge_headers
        self.table_camera: dict[int, int] = {}
        for cam in r.json()["data"]["cameras"]:
            for roi in cam["rois"]:
                self.table_camera.setdefault(int(roi["table_id"]), int(cam["id"]))
        self.tables = [tid for tid in tables if tid in self.table_camera and tables[tid].get("status") == "free"]
        if not self.tables:
            raise SystemExit("no free tables with a camera ROI: reseed the database (migrate:fresh + DemoSeeder)")
        print(f"org={self.org_id} venue={self.venue_id} channel={self.channel} driven tables={len(self.tables)}", flush=True)

    # ---- websocket clients ---------------------------------------------------------------------------------------
    async def connect_client(self, c: Client, sem: asyncio.Semaphore) -> bool:
        assert self.http is not None
        a = self.args
        async with sem:
            t0 = time.perf_counter()
            try:
                url = f"ws://{a.ws}/app/{a.app_key}?protocol=7&client=hv-ws-load&version=1.0&flash=false"
                c.ws = await websockets.connect(url, ping_interval=None, max_size=2**20, open_timeout=30)
                hello = json.loads(await asyncio.wait_for(c.ws.recv(), 30))
                if hello.get("event") != "pusher:connection_established":
                    raise RuntimeError(f"unexpected hello {hello}")
                socket_id = json.loads(hello["data"])["socket_id"]
                res = await self.http.post(
                    f"{self.api()}/broadcasting/auth",
                    data={"socket_id": socket_id, "channel_name": self.channel},
                    headers=self.user_headers,
                    timeout=60,
                )
                if res.status_code != 200:
                    raise RuntimeError(f"auth HTTP {res.status_code}")
                await c.ws.send(json.dumps({"event": "pusher:subscribe", "data": {"auth": res.json()["auth"], "channel": self.channel}}))
                while True:
                    msg = json.loads(await asyncio.wait_for(c.ws.recv(), 30))
                    if msg.get("event") == "pusher_internal:subscription_succeeded":
                        break
                    if msg.get("event") == "pusher:error":
                        raise RuntimeError(f"pusher error {msg} (socket {socket_id}, auth {res.json()['auth']})")
                c.connected_at = time.time()
                self.connect_ms.append((time.perf_counter() - t0) * 1000)
                return True
            except Exception as e:  # noqa: BLE001 - the load client reports every failure kind
                self.err(f"connect: {type(e).__name__}: {str(e)[:600]}")
                return False

    async def reader(self, c: Client) -> None:
        assert c.ws is not None
        try:
            async for raw in c.ws:
                now = time.time()
                msg = json.loads(raw)
                ev = msg.get("event")
                if ev == "pusher:ping":
                    await c.ws.send(json.dumps({"event": "pusher:pong", "data": "{}"}))
                elif ev == "TableUpdated":
                    c.messages += 1
                    self.on_table_updated(c, msg, now)
        except websockets.ConnectionClosed as e:
            c.closed = True
            c.close_reason = f"{e.rcvd.code if e.rcvd else '?'} {e.rcvd.reason if e.rcvd else ''}".strip()
        except Exception as e:  # noqa: BLE001
            c.closed = True
            c.close_reason = f"{type(e).__name__}: {e}"

    def on_table_updated(self, c: Client, msg: dict, now: float) -> None:
        table = json.loads(msg["data"])["table"]
        tid = int(table["id"])
        status = table["status"]
        recs = self.records.get(tid, [])
        i = c.next_idx.get(tid, 0)
        while i < len(recs) and recs[i].status != status:  # an event this client never got (counted as lost later)
            i += 1
        if i >= len(recs):
            c.unmatched += 1
            return
        rec = recs[i]
        rec.received[c.idx] = now
        if rec.first == 0.0:
            rec.first = now
            w = self.waiters.get(tid)
            if w is not None:
                w.set()
        c.next_idx[tid] = i + 1

    # ---- driver --------------------------------------------------------------------------------------------------
    def batch(self, table_id: int, step: int, t0: datetime) -> list[dict]:
        cam = self.table_camera[table_id]

        def item(offset: int, people: int, tableware: bool) -> dict:
            return {
                "uuid": str(uuid.uuid4()),
                "camera_id": cam,
                "table_id": table_id,
                "occurred_at": iso(t0 + timedelta(seconds=offset)),
                "people_count": people,
                "staff_count": 0,
                "tableware": tableware,
                "confidence": 0.9,
                "occluded": False,
            }

        span = STEP_SPAN[step]
        if step == 0:
            return [item(0, 3, True), item(span, 3, True)]  # guests present for seat_confirm_sec -> seated
        if step == 1:
            return [item(0, 0, True), item(span, 0, True)]  # guests gone for leave_confirm_sec, dishes still there -> cleaning
        return [item(0, 0, False), item(span, 0, False)]  # no dishes for free_confirm_sec -> free

    async def send(self, table_id: int, step: int, t0: datetime) -> Record:
        assert self.http is not None
        rec = Record(table_id, STEP_STATUS[step], time.time())
        self.records.setdefault(table_id, []).append(rec)
        w = asyncio.Event()
        self.waiters[table_id] = w
        try:
            res = await self.http.post(f"{self.api()}/api/edge/v1/observations", json={"items": self.batch(table_id, step, t0)}, headers=self.edge_headers, timeout=60)
            rec.posted = time.time()
            if res.status_code != 200:
                self.err(f"observations HTTP {res.status_code}")
            else:
                data = res.json()["data"]
                if data["rejected"]:
                    self.err("observations rejected")
        except Exception as e:  # noqa: BLE001
            self.err(f"observations {type(e).__name__}")
        try:
            await asyncio.wait_for(w.wait(), self.args.event_timeout)
        except TimeoutError:
            self.err("no TableUpdated within event timeout")
        return rec

    async def drive(self, duration: float) -> int:
        """Sends `rate` events/s for `duration` seconds; a table is busy until its previous event arrived."""
        a = self.args
        n = len(self.tables)
        cycle_span = sum(STEP_SPAN)
        total = int(a.rate * duration) + n
        # timelines start in the past so that the last observation of the run lands about 'now'
        cycles = total // (3 * n) + 2
        now = datetime.now(UTC).replace(microsecond=0)
        base = now - timedelta(seconds=cycles * cycle_span + 30)
        t0 = {t: base for t in self.tables}
        step = {t: 0 for t in self.tables}
        busy: set[int] = set()
        tasks: list[asyncio.Task] = []
        sent = 0
        start = time.perf_counter()
        tick = 0
        order = itertools.cycle(self.tables)

        async def one(t: int) -> None:
            s = step[t]
            at = t0[t]
            await self.send(t, s, at)
            t0[t] = at + timedelta(seconds=STEP_SPAN[s] + 1)
            step[t] = (s + 1) % 3
            busy.discard(t)

        while time.perf_counter() - start < duration:
            tick += 1
            target = start + tick / a.rate
            delay = target - time.perf_counter()
            if delay > 0:
                await asyncio.sleep(delay)
            for _ in range(n):  # next idle table, round robin
                t = next(order)
                if t not in busy:
                    busy.add(t)
                    tasks.append(asyncio.create_task(one(t)))
                    sent += 1
                    break
            else:
                self.err("tick skipped: all tables busy")
        await asyncio.gather(*tasks)
        return sent

    # ---- run -----------------------------------------------------------------------------------------------------
    async def run(self) -> int:
        a = self.args
        limits = httpx.Limits(max_connections=200, max_keepalive_connections=100)
        async with httpx.AsyncClient(limits=limits, timeout=30) as http:
            self.http = http
            await self.setup()
            self.clients = [Client(i) for i in range(a.clients)]
            sem = asyncio.Semaphore(a.connect_concurrency)
            t0 = time.perf_counter()
            ok = await asyncio.gather(*(self.connect_client(c, sem) for c in self.clients))
            connected = [c for c, good in zip(self.clients, ok, strict=True) if good]
            print(f"connections established: {len(connected)}/{a.clients} in {time.perf_counter() - t0:.1f} s", flush=True)
            if not connected:
                print("errors:", json.dumps(self.errors, ensure_ascii=False))
                return 2
            readers = [asyncio.create_task(self.reader(c)) for c in connected]
            self.connected = connected
            await asyncio.sleep(a.settle)
            print(f"driving {a.rate} events/s for {a.duration} s ...", flush=True)
            t_run = time.perf_counter()
            sent = await self.drive(a.duration)
            await asyncio.sleep(a.drain)
            run_s = time.perf_counter() - t_run
            still = sum(1 for c in connected if c.closed)
            for c in connected:
                if c.ws is not None and not c.closed:
                    await c.ws.close()
            await asyncio.gather(*readers, return_exceptions=True)
            self.report(sent, run_s, len(connected), still)
        return 0

    def report(self, sent: int, run_s: float, connected: int, dropped_conns: int) -> None:
        all_recs = [r for rs in self.records.values() for r in rs]
        delivered_any = [r for r in all_recs if r.first > 0]
        expected_pairs = len(all_recs) * connected
        got_pairs = sum(len(r.received) for r in all_recs)
        lat_all: list[float] = []
        lat_first: list[float] = []
        lat_post: list[float] = []
        for r in all_recs:
            if r.first:
                lat_first.append((r.first - r.sent) * 1000)
            if r.posted:
                lat_post.append((r.posted - r.sent) * 1000)
            lat_all.extend((t - r.sent) * 1000 for t in r.received.values())
        print("\n=== WebSocket load result ===")
        print(f"connections: {connected}/{self.args.clients} established; closed during the run: {dropped_conns}")
        if self.connect_ms:
            print(f"connect+auth+subscribe time per client: p50 {pct(self.connect_ms, .5):.0f} ms, p95 {pct(self.connect_ms, .95):.0f} ms, max {max(self.connect_ms):.0f} ms")
        print(f"events sent (observation batches that change a table): {len(all_recs)} in {self.args.duration:.0f} s of sending ({len(all_recs) / self.args.duration:.2f}/s), {run_s:.0f} s with the drain")
        print(f"events that reached at least one client: {len(delivered_any)}; reached none: {len(all_recs) - len(delivered_any)}")
        print(f"deliveries expected (events x connections): {expected_pairs}; received: {got_pairs}; lost: {expected_pairs - got_pairs} ({100 * (expected_pairs - got_pairs) / max(expected_pairs, 1):.3f}%)")
        print(f"POST /observations round trip: p50 {pct(lat_post, .5):.0f} ms, p95 {pct(lat_post, .95):.0f} ms")
        for name, vals in (("per delivery (all clients)", lat_all), ("first client per event", lat_first)):
            if vals:
                print(f"latency send->TableUpdated, {name}: n={len(vals)} p50 {pct(vals, .5):.0f} ms, p95 {pct(vals, .95):.0f} ms, p99 {pct(vals, .99):.0f} ms, max {max(vals):.0f} ms, mean {statistics.fmean(vals):.0f} ms")
        spread = [(max(r.received.values()) - min(r.received.values())) * 1000 for r in all_recs if len(r.received) > 1]
        if spread:
            print(f"fan-out spread of one event (last client - first client): p50 {pct(spread, .5):.0f} ms, p95 {pct(spread, .95):.0f} ms, max {max(spread):.0f} ms")
        unmatched = sum(c.unmatched for c in self.clients)
        print(f"TableUpdated messages received: {sum(c.messages for c in self.clients)} (unmatched to a request: {unmatched})")
        for c in self.clients:
            if c.closed:
                print(f"  client {c.idx} closed: {c.close_reason}")
                break
        if self.errors:
            print("errors:", json.dumps(self.errors, ensure_ascii=False))
        verdict = "MET" if lat_all and pct(lat_all, .95) <= 3000 and got_pairs == expected_pairs else "NOT MET"
        print(f"target p95 <= 3000 ms with no loss: {verdict}")
        if self.args.json:
            with open(self.args.json, "w", encoding="utf-8") as f:
                json.dump({"p50": pct(lat_all, .5), "p95": pct(lat_all, .95), "p99": pct(lat_all, .99), "expected": expected_pairs, "received": got_pairs}, f)


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--api", default="http://127.0.0.1:8091", help="backend base URL(s), comma separated, used round robin")
    p.add_argument("--ws", default="127.0.0.1:8092", help="Reverb host:port")
    p.add_argument("--app-key", required=True, help="REVERB_APP_KEY of the Reverb instance")
    p.add_argument("--login", default="owner@demo.test")
    p.add_argument("--password", default="Password123!")
    p.add_argument("--device-token", default="hv_demo_token")
    p.add_argument("--clients", type=int, default=100)
    p.add_argument("--rate", type=float, default=2.0, help="events (observation batches) per second")
    p.add_argument("--duration", type=float, default=120.0)
    p.add_argument("--settle", type=float, default=2.0, help="seconds between the last subscription and the first event")
    p.add_argument("--drain", type=float, default=10.0, help="seconds to wait for late events after the last send")
    p.add_argument("--event-timeout", type=float, default=20.0, help="a table is released if its event did not arrive in this time")
    p.add_argument("--connect-concurrency", type=int, default=20)
    p.add_argument("--json", default=None, help="write the summary to this file")
    args = p.parse_args(argv)
    return asyncio.run(Load(args).run())


if __name__ == "__main__":
    sys.exit(main())
