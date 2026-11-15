from __future__ import annotations

import random
from pathlib import Path
from typing import Any

import httpx
import pytest

from fake_api import FakeApi, body, error, ok
from hallvision_edge.api_client import DeviceRejected
from hallvision_edge.clock import FakeClock
from hallvision_edge.outbox import Outbox
from hallvision_edge.sender import OutboxSender


def obs(n: int) -> dict[str, Any]:
    return {"uuid": f"00000000-0000-4000-8000-{n:012d}", "camera_id": 11, "table_id": 12,
            "people_count": n % 5}  # fmt: skip


@pytest.fixture
def outbox(tmp_path: Path, clock: FakeClock) -> Outbox:
    return Outbox(tmp_path / "outbox.db", clock=clock, rng=random.Random(1))


def test_put_is_idempotent_and_ordered(outbox: Outbox, clock: FakeClock) -> None:
    for i in range(5):
        assert outbox.put("observations", obs(i))
        clock.advance(0.1)
    assert not outbox.put("observations", obs(2))  # same uuid
    outbox.put("flow", {"camera_id": 11, "bucket_start": "x"}, uuid="flow:11:None:x")
    assert outbox.size() == 6 and outbox.size("flow") == 1
    assert [i.payload["uuid"][-1] for i in outbox.due("observations")] == list("01234")
    assert len(outbox.due("observations", limit=2)) == 2
    with pytest.raises(ValueError):
        outbox.put("flow", {"camera_id": 1})


def test_survives_restart(tmp_path: Path, clock: FakeClock) -> None:
    first = Outbox(tmp_path / "o.db", clock=clock)
    first.put("observations", obs(1))
    first.close()
    assert Outbox(tmp_path / "o.db", clock=clock).size() == 1


def test_retry_backoff_with_jitter(outbox: Outbox, clock: FakeClock) -> None:
    outbox.put("observations", obs(1))
    item_id = outbox.due("observations")[0].id
    delays = []
    for _ in range(8):
        now = clock.time()
        outbox.retry([item_id], now)
        # not due right after a failure
        assert outbox.due("observations", now=now) == []
        lo = 0.0
        while outbox.due("observations", now=now + lo) == []:
            lo += 0.05
        delays.append(lo)
    nominal = [2, 4, 8, 16, 32, 60, 60, 60]
    for got, want in zip(delays, nominal, strict=True):
        assert want * 0.8 - 0.05 <= got <= want * 1.2 + 0.05
    assert outbox.due("observations", now=clock.time() + 100)[0].attempts == 8


def test_ttl_purge(outbox: Outbox, clock: FakeClock) -> None:
    outbox.put("observations", obs(1))
    clock.advance(71 * 3600)
    outbox.put("flow", {"a": 1}, uuid="flow:1")
    assert outbox.purge_expired() == 0
    clock.advance(2 * 3600)
    assert outbox.purge_expired() == 1
    assert outbox.size("observations") == 0 and outbox.size("flow") == 1


def test_size_limit_drops_oldest_observations_keeps_flow(tmp_path: Path, clock: FakeClock) -> None:
    box = Outbox(tmp_path / "s.db", clock=clock, max_bytes=200_000)
    pad = "x" * 500
    for i in range(50):
        box.put("flow", {"pad": pad, "i": i}, uuid=f"flow:{i}")
    for i in range(1000):
        clock.advance(0.01)
        box.put("observations", {**obs(i), "pad": pad})
    assert box.used_bytes() > 200_000
    removed = box.enforce_size_limit(chunk=100)
    assert removed > 0 and box.used_bytes() <= 200_000
    assert box.size("flow") == 50
    remaining = box.due("observations", limit=2000, now=clock.time() + 1)
    assert remaining[-1].payload["uuid"] == obs(999)["uuid"]  # newest kept
    assert remaining[0].payload["uuid"] != obs(0)["uuid"]


def test_dead_letter(outbox: Outbox) -> None:
    outbox.put("observations", obs(1))
    item = outbox.due("observations")[0]
    outbox.dead_letter([item.id], "unknown_table")
    assert outbox.size() == 0
    [dead] = outbox.dead_letters()
    assert dead["reason"] == "unknown_table" and dead["payload"]["uuid"] == obs(1)["uuid"]


# --- sender -------------------------------------------------------------------------------------
def accepted(request: httpx.Request) -> httpx.Response:
    items = body(request)["items"]
    return ok({"accepted": len(items), "duplicates": 0, "rejected": []})


def test_offline_then_online_preserves_order(outbox: Outbox, clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on("POST", "/observations", lambda r: (_ for _ in ()).throw(httpx.ConnectError("down")))
    sender = OutboxSender(outbox, api.client(), clock=clock)
    for i in range(450):
        outbox.put("observations", obs(i))
        clock.advance(0.01)
    report = sender.send_once()
    assert report.sent == 0 and report.retried == 200 and outbox.size() == 450
    api.on("POST", "/observations", accepted)  # connection is back
    clock.advance(120)
    for _ in range(3):
        sender.send_once()
        clock.advance(120)
    assert outbox.size() == 0
    batches = [body(r)["items"] for r in api.calls("POST", "/observations")[1:]]
    assert all(len(b) <= 200 for b in batches)
    sent = [item["uuid"] for b in batches for item in b]
    assert sent == [obs(i)["uuid"] for i in range(450)]
    assert all(r.headers["Authorization"] == "Bearer hv_5_secret" for r in api.requests)


def test_server_errors_are_retried_4xx_dead_lettered(outbox: Outbox, clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on(
        "POST",
        "/observations",
        lambda r: error(503, "server_error"),
        lambda r: error(429, "rate_limited"),
        lambda r: error(408, "timeout"),
        lambda r: error(422, "validation_failed"),
    )
    sender = OutboxSender(outbox, api.client(), clock=clock)
    outbox.put("observations", obs(1))
    for _ in range(3):
        report = sender.send_once()
        assert report.retried == 1
        clock.advance(100)
    report = sender.send_once()
    assert report.dead == 1 and outbox.size() == 0
    assert outbox.dead_letters()[0]["reason"] == "http_422:validation_failed"


def test_rejected_items_go_to_dead_letter(outbox: Outbox, clock: FakeClock) -> None:
    api = FakeApi(clock)
    rejected = obs(2)["uuid"]
    api.on(
        "POST",
        "/observations",
        lambda r: ok({"accepted": 2, "duplicates": 0,
                      "rejected": [{"uuid": rejected, "reason": "unknown_table"}]}),
    )  # fmt: skip
    for i in range(3):
        outbox.put("observations", obs(i))
    report = OutboxSender(outbox, api.client(), clock=clock).send_once()
    assert report.sent == 2 and report.rejected == 1 and outbox.size() == 0
    assert outbox.dead_letters()[0]["uuid"] == rejected


def test_flow_is_sent_to_flow_endpoint(outbox: Outbox, clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on("POST", "/flow", lambda r: ok({"accepted": len(body(r)["items"])}))
    outbox.put("flow", {"camera_id": 11, "area_id": None, "bucket_start": "t"}, uuid="flow:a")
    assert OutboxSender(outbox, api.client(), clock=clock).send_once().sent == 1
    assert body(api.calls("POST", "/flow")[0])["items"][0]["camera_id"] == 11


@pytest.mark.parametrize(
    ("status", "code", "reason"),
    [(401, "unauthenticated", None), (403, "device_not_activated", "disabled")],
)
def test_device_rejection_stops_sender_and_keeps_data(
    outbox: Outbox, clock: FakeClock, status: int, code: str, reason: str | None
) -> None:
    api = FakeApi(clock)
    api.on("POST", "/observations", lambda r: error(status, code, {"reason": reason}))
    outbox.put("observations", obs(1))
    fatal: list[DeviceRejected] = []
    sender = OutboxSender(outbox, api.client(), clock=clock, on_fatal=fatal.append)
    sender.run()  # returns instead of looping forever
    assert len(fatal) == 1 and outbox.size() == 1
    assert "disabled" in fatal[0].human_reason or "activate" in fatal[0].human_reason


def test_housekeeping_runs_in_sender(outbox: Outbox, clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on("POST", "/observations", lambda r: error(503, "server_error"))
    outbox.put("observations", obs(1))
    sender = OutboxSender(outbox, api.client(), clock=clock)
    clock.advance(73 * 3600)
    sender.send_once()
    assert outbox.size() == 0
