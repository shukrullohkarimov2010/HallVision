from __future__ import annotations

import json
from pathlib import Path
from typing import Any

import httpx
import pytest

from fake_api import FakeApi, body, error, ok
from hallvision_edge.agent import Agent
from hallvision_edge.api_client import DeviceRejected
from hallvision_edge.capture import FileSource
from hallvision_edge.clips import FaceBlurrer, FaceDetector
from hallvision_edge.clock import FakeClock
from hallvision_edge.config import DetectorSpec
from hallvision_edge.detect import Detector, FakeDetector
from hallvision_edge.settings import Settings
from hallvision_edge.sync import SyncWorker
from synth import make_video


class NoFaces(FaceDetector):
    def detect(self, image: Any) -> list[tuple[int, int, int, int]]:
        return []


ROI_A = [[0.1, 0.4], [0.3, 0.4], [0.3, 0.7], [0.1, 0.7]]
ROI_B = [[0.5, 0.4], [0.7, 0.4], [0.7, 0.7], [0.5, 0.7]]


def config_body(version: int, video: Path, roi: list[list[float]] = ROI_A) -> dict[str, Any]:
    return {
        "data": {
            "config_version": version,
            "venue": {"id": 3, "timezone": "Asia/Almaty"},
            "settings": {"smoothing_sec": 3, "obs_heartbeat_sec": 10},
            "model": {"detector": {"name": "fake", "version": "1"}},
            "cameras": [
                {
                    "id": 11,
                    "name": "Hall",
                    "source_type": "file",
                    "file_path": str(video),
                    "fps_target": 3,
                    "rois": [{"table_id": 12, "polygon": roi}],
                    "areas": [],
                }
            ],
        }
    }


def config_handler(state: dict[str, Any]) -> Any:
    def handle(request: httpx.Request) -> httpx.Response:
        version = state["version"]
        etag = f'"{version}"'
        if request.headers.get("If-None-Match") == etag:
            return httpx.Response(304, headers={"ETag": etag})
        return httpx.Response(200, json=state["body"](version), headers={"ETag": etag})

    return handle


class Env:
    def __init__(self, tmp_path: Path, clock: FakeClock, detector: bool = True) -> None:
        self.clock = clock
        self.video = make_video(tmp_path / "hall.mp4", seconds=4, fps=6)
        self.state: dict[str, Any] = {"version": 1}
        self.state["body"] = lambda v: config_body(v, self.video, ROI_A if v == 1 else ROI_B)
        self.api = FakeApi(clock)
        self.api.on("GET", "/config", config_handler(self.state))
        self.api.on("GET", "/commands", lambda r: ok(self.state.get("commands", [])))
        self.api.on("POST", "*", lambda r: ok({}))
        self.api.on("POST", "/heartbeat", self.heartbeat)
        self.heartbeats: list[dict[str, Any]] = []
        self.results: dict[int, tuple[str, dict[str, Any]]] = {}
        self.settings = Settings(data_dir=tmp_path / "data", api_url="http://api.test")
        self.agent = Agent(
            self.settings,
            self.api.client(),
            clock,
            source_factory=lambda cam: FileSource(cam.file_path or "", loop=True, clock=clock),
            detector_loader=self.load_detector if detector else (lambda spec: (None, "no model")),
            threaded=False,
            blurrer_loader=lambda models_dir: FaceBlurrer(NoFaces()),
        )
        self.worker = SyncWorker(self.agent, poll_interval_sec=5, heartbeat_interval_sec=30)

    def load_detector(self, spec: DetectorSpec) -> tuple[Detector | None, str | None]:
        return FakeDetector.color_markers(), None

    def heartbeat(self, request: httpx.Request) -> httpx.Response:
        self.heartbeats.append(body(request))
        return ok({"config_version": self.state["version"], "commands_pending": 0})

    def route_results(self) -> None:
        def handle(request: httpx.Request) -> httpx.Response:
            cmd_id = int(request.url.path.split("/")[-2])
            payload = body(request)
            self.results[cmd_id] = (payload["status"], payload["result"])
            return ok({"id": cmd_id})

        self.api.on("POST", "*", handle)


@pytest.fixture
def env(tmp_path: Path, clock: FakeClock) -> Env:
    return Env(tmp_path, clock)


def run_for(env: Env, seconds: int) -> None:
    for _ in range(seconds):
        env.worker.step()
        env.clock.advance(1)


# --- configuration --------------------------------------------------------------------------------
def test_changed_roi_is_applied_within_35_seconds(env: Env) -> None:
    run_for(env, 2)
    assert env.agent.config is not None and env.agent.config.config_version == 1
    rt = env.agent.cameras[11]
    assert rt.processor.rois[0].polygon[0] == (0.1, 0.4)
    assert env.agent.etag == '"1"'

    env.state["version"] = 2  # ROI edited in the cabinet
    changed_at = env.clock.time()
    applied_at = None
    for _ in range(40):
        env.worker.step()
        if env.agent.config.config_version == 2:
            applied_at = env.clock.time()
            break
        env.clock.advance(1)
    assert applied_at is not None and applied_at - changed_at <= 35
    assert env.agent.cameras[11] is rt  # the camera was not restarted
    assert rt.processor.rois[0].polygon[0] == (0.5, 0.4)
    assert env.agent.etag == '"2"'


def test_config_poll_sends_etag_and_gets_304(env: Env) -> None:
    run_for(env, 70)  # two config polls after the first
    calls = env.api.calls("GET", "/config")
    assert len(calls) >= 3
    assert "If-None-Match" not in calls[0].headers
    assert all(c.headers["If-None-Match"] == '"1"' for c in calls[1:])
    assert env.agent.config is not None and env.agent.config.config_version == 1


def test_config_is_cached_and_used_offline(env: Env, tmp_path: Path, clock: FakeClock) -> None:
    run_for(env, 1)
    saved = json.loads((env.settings.data_dir / "config.json").read_text(encoding="utf-8"))
    assert saved["etag"] == '"1"'
    offline = FakeApi(clock)
    offline.on("GET", "*", lambda r: error(503, "unavailable"))
    agent = Agent(
        env.settings,
        offline.client(),
        clock,
        source_factory=env.agent.open_source,
        detector_loader=env.load_detector,
        threaded=False,
        blurrer_loader=lambda models_dir: None,
    )
    agent.start()
    assert agent.config is not None and set(agent.cameras) == {11}
    assert agent.detector is not None


def test_camera_removed_and_source_change_restarts_capture(env: Env) -> None:
    run_for(env, 1)
    first = env.agent.cameras[11].capture
    assert env.agent.config is not None
    moved = env.agent.config.model_copy(
        update={
            "cameras": [
                env.agent.config.cameras[0].model_copy(update={"file_path": str(env.video) + "x"})
            ]
        }
    )
    env.agent.apply_config(moved)
    second = env.agent.cameras[11].capture
    assert second is not first and first.stopped
    env.agent.apply_config(moved.model_copy(update={"cameras": []}))
    assert env.agent.cameras == {} and second.stopped


# --- heartbeat ------------------------------------------------------------------------------------
def test_heartbeat_body_matches_the_api_contract(env: Env) -> None:
    run_for(env, 1)
    for _ in range(5):
        env.agent.cameras[11].capture.step()
        env.clock.advance(0.4)
    run_for(env, 1)
    hb = env.heartbeats[0]
    assert set(hb) == {
        "agent_version", "model_version", "uptime_sec", "cpu_pct", "mem_pct", "gpu_pct",
        "temp_c", "disk_free_gb", "outbox_size", "clock_skew_ms", "cameras",
    }  # fmt: skip
    assert hb["model_version"] == "1" and hb["gpu_pct"] is None
    assert hb["clock_skew_ms"] is not None  # computed from X-Server-Time of earlier calls
    cam = hb["cameras"][0]
    assert set(cam) == {"id", "status", "fps", "last_frame_at", "latency_ms"}
    assert cam["id"] == 11 and cam["status"] in {"online", "unknown"}
    later = env.agent.heartbeat_body()
    assert later["cameras"][0]["status"] == "online"
    assert later["cameras"][0]["last_frame_at"].endswith("Z")


def test_degraded_when_model_is_missing(tmp_path: Path, clock: FakeClock) -> None:
    env = Env(tmp_path, clock, detector=False)
    run_for(env, 1)
    for _ in range(3):
        env.agent.cameras[11].capture.step()
    body_ = env.agent.heartbeat_body()
    assert body_["model_version"] is None
    assert body_["cameras"][0]["status"] == "degraded"
    assert env.agent.degraded_reason == "no model"
    assert env.agent.retry_detector() is False


def test_heartbeat_answer_with_pending_commands_polls_immediately(env: Env) -> None:
    env.api.on("POST", "/heartbeat", lambda r: ok({"config_version": 1, "commands_pending": 2}))
    env.worker.step()  # initial config, commands, heartbeat
    before = len(env.api.calls("GET", "/commands"))
    env.clock.advance(1)
    env.worker.step()  # heartbeat marked the command poll as due again
    assert len(env.api.calls("GET", "/commands")) == before + 1


# --- commands -------------------------------------------------------------------------------------
def feed(env: Env, steps: int = 6) -> None:
    capture = env.agent.cameras[11].capture
    for _ in range(steps):
        capture.step()
        env.clock.advance(0.2)


def test_restart_camera_and_unknown_camera(env: Env) -> None:
    env.worker.step()
    env.route_results()
    env.state["commands"] = [
        {"id": 1, "type": "restart_camera", "payload": {"camera_id": 11}},
        {"id": 2, "type": "restart_camera", "payload": {"camera_id": 99}},
        {"id": 3, "type": "reboot", "payload": {}},
    ]
    env.worker.commands.poll()
    assert env.results[1] == ("done", {})
    assert env.results[2][0] == "failed" and env.results[2][1]["error"] == "unknown_camera"
    assert env.results[3] == ("failed", {"error": "unsupported_command", "type": "reboot"})


def test_refresh_config_command(env: Env) -> None:
    env.worker.step()
    env.route_results()
    env.state["version"] = 2
    env.state["commands"] = [{"id": 5, "type": "refresh_config", "payload": {}}]
    env.worker.commands.poll()
    assert env.results[5] == ("done", {"config_version": 2})
    assert env.agent.config is not None and env.agent.config.config_version == 2


def test_snapshot_command_uploads_jpeg(env: Env) -> None:
    env.worker.step()
    feed(env)
    uploads: list[httpx.Request] = []

    def storage(request: httpx.Request) -> httpx.Response:
        uploads.append(request)
        return httpx.Response(200)

    env.api.on("PUT", "*", storage)
    env.api.on(
        "POST",
        "/snapshots",
        lambda r: ok(
            {"upload_url": "http://minio.test/b/s.jpg?sig=1", "headers": {"x-amz-meta": "1"}}
        ),
    )
    env.api.on("POST", "/snapshots/complete", lambda r: ok({"camera_id": 11}))
    env.route_results()
    env.state["commands"] = [{"id": 7, "type": "snapshot", "payload": {"camera_id": 11}}]
    env.worker.commands.poll()
    status, result = env.results[7]
    assert status == "done" and 0 < result["bytes"] <= 500 * 1024
    assert uploads[0].content[:2] == b"\xff\xd8" and uploads[0].headers["x-amz-meta"] == "1"
    assert uploads[0].headers["Content-Type"] == "image/jpeg"
    assert "Authorization" not in uploads[0].headers
    assert body(env.api.calls("POST", "/snapshots")[0]) == {"camera_id": 11}


def test_snapshot_fails_cleanly_when_upload_is_rejected(env: Env) -> None:
    env.worker.step()
    feed(env)
    env.api.on("PUT", "*", lambda r: httpx.Response(403))
    env.api.on(
        "POST", "/snapshots", lambda r: ok({"upload_url": "http://minio.test/s", "headers": {}})
    )
    env.route_results()
    env.state["commands"] = [{"id": 8, "type": "snapshot", "payload": {"camera_id": 11}}]
    env.worker.commands.poll()
    assert env.results[8][0] == "failed"


def test_test_camera_reports_resolution(env: Env) -> None:
    env.worker.step()
    env.route_results()
    env.state["commands"] = [{"id": 9, "type": "test_camera", "payload": {"camera_id": 11}}]
    env.worker.commands.poll()  # no frame yet in the ring: the camera is opened once
    assert env.results[9] == ("done", {"online": True, "resolution": {"w": 320, "h": 240}})
    feed(env)
    env.state["commands"] = [{"id": 10, "type": "test_camera", "payload": {"camera_id": 11}}]
    env.worker.commands.poll()  # live frame: answered from the running capture
    assert env.results[10] == ("done", {"online": True, "resolution": {"w": 320, "h": 240}})


def test_test_camera_unreachable_is_failed(env: Env) -> None:
    env.worker.step()
    assert env.agent.config is not None
    broken = env.agent.config.cameras[0].model_copy(update={"file_path": "/nonexistent/x.mp4"})
    env.agent.apply_config(env.agent.config.model_copy(update={"cameras": [broken]}))
    env.route_results()
    env.state["commands"] = [{"id": 11, "type": "test_camera", "payload": {"camera_id": 11}}]
    env.worker.commands.poll()
    status, result = env.results[11]
    assert status == "failed" and result["online"] is False and result["error"] == "unreachable"


def test_test_camera_for_a_new_camera_refreshes_config(env: Env) -> None:
    env.worker.step()
    assert env.agent.config is not None
    env.agent.apply_config(env.agent.config.model_copy(update={"cameras": []}))
    env.route_results()
    env.state["commands"] = [{"id": 12, "type": "test_camera", "payload": {"camera_id": 11}}]
    env.worker.commands.poll()
    assert env.results[12][0] == "done" and 11 in env.agent.cameras


def test_redelivered_command_is_not_executed_twice(env: Env) -> None:
    env.worker.step()
    posted: list[int] = []

    def result(request: httpx.Request) -> httpx.Response:
        posted.append(int(request.url.path.split("/")[-2]))
        return ok({})

    env.api.on("POST", "*", result)
    restarts = 0
    capture = env.agent.cameras[11].capture
    original = capture.request_restart

    def counting() -> None:
        nonlocal restarts
        restarts += 1
        original()

    capture.request_restart = counting  # type: ignore[method-assign]
    env.state["commands"] = [{"id": 20, "type": "restart_camera", "payload": {"camera_id": 11}}]
    env.worker.commands.poll()
    env.worker.commands.poll()  # server redelivered after 120 s because the answer got lost
    assert restarts == 1 and posted == [20, 20]


def test_lost_command_result_does_not_crash(env: Env) -> None:
    env.worker.step()
    env.api.on("POST", "*", lambda r: error(500, "boom"))
    env.state["commands"] = [{"id": 21, "type": "restart_camera", "payload": {"camera_id": 11}}]
    env.worker.commands.poll()  # logged, retried on redelivery


# --- fatal errors ---------------------------------------------------------------------------------
def test_device_disabled_stops_the_agent(env: Env) -> None:
    env.api.on(
        "GET", "/config", lambda r: error(403, "device_not_activated", {"reason": "disabled"})
    )
    env.worker.step()
    assert env.agent.stop_event.is_set() and isinstance(env.agent.fatal, DeviceRejected)
    assert "disabled" in env.agent.fatal.human_reason


def test_stop_flushes_partial_flow_and_sends_outbox(env: Env) -> None:
    env.worker.step()
    for _ in range(12):
        draw = env.agent.cameras[11]
        draw.capture.step()
        env.agent.inference.step()
        env.clock.advance(0.34)
    env.api.on(
        "POST", "/observations", lambda r: ok({"accepted": 1, "duplicates": 0, "rejected": []})
    )
    env.api.on("POST", "/flow", lambda r: ok({"accepted": 1}))
    env.agent.stop()
    assert env.api.calls("POST", "/flow") or env.api.calls("POST", "/observations")
    assert env.agent.stop_event.is_set()


def test_cli_run_requires_activation_and_stops_on_rejection(
    tmp_path: Path,
    monkeypatch: pytest.MonkeyPatch,
    clock: FakeClock,
    capsys: pytest.CaptureFixture[str],
) -> None:
    from hallvision_edge.cli import main
    from hallvision_edge.state import DeviceState, StateStore

    monkeypatch.setenv("HV_DATA_DIR", str(tmp_path))
    assert main(["run"]) == 1
    assert "hv-edge activate" in capsys.readouterr().err
    StateStore(tmp_path).save_device(DeviceState(5, "hv_5_tok"))
    api = FakeApi(clock)
    api.on("GET", "/config", lambda r: error(401, "unauthenticated"))
    monkeypatch.setattr("hallvision_edge.cli.make_api", lambda settings, token: api.client(token))
    assert main(["run"]) == 1
    assert "invalid or revoked" in capsys.readouterr().err


def test_threaded_agent_end_to_end(tmp_path: Path) -> None:
    """Real threads and the system clock: video -> detector -> outbox -> POST /observations."""
    import time

    from hallvision_edge.clock import SystemClock
    from synth import GREEN, draw_box

    clock = SystemClock()

    def person(t: float, img: Any) -> None:
        draw_box(img, (0.15, 0.3, 0.28, 0.7), GREEN)

    video = make_video(tmp_path / "hall.mp4", seconds=2, fps=6, painter=person)
    api = FakeApi(clock)
    state: dict[str, Any] = {"version": 1, "body": lambda v: config_body(v, video)}
    api.on("GET", "/config", config_handler(state))
    api.on("GET", "/commands", lambda r: ok([]))
    api.on("POST", "/heartbeat", lambda r: ok({"config_version": 1, "commands_pending": 0}))
    api.on("POST", "/observations", lambda r: ok({"accepted": 1, "duplicates": 0, "rejected": []}))
    api.on("POST", "/flow", lambda r: ok({"accepted": 1}))
    settings = Settings(data_dir=tmp_path / "data", api_url="http://api.test")
    agent = Agent(
        settings,
        api.client(),
        clock,
        source_factory=lambda cam: FileSource(cam.file_path or "", loop=True, speed=4.0),
        detector_loader=lambda spec: (FakeDetector.color_markers(), None),
        blurrer_loader=lambda d: None,
    )
    agent.sync_config()
    agent.start()
    worker = SyncWorker(agent, poll_interval_sec=0.2, heartbeat_interval_sec=0.5, tick_sec=0.1)
    worker.start()
    try:
        deadline = time.monotonic() + 15

        def sent() -> list[dict[str, Any]]:
            return [i for r in api.calls("POST", "/observations") for i in body(r)["items"]]

        while time.monotonic() < deadline and not (
            any(i["people_count"] == 1 for i in sent()) and api.calls("POST", "/heartbeat")
        ):
            time.sleep(0.1)
        items = sent()
        assert items, "no observations reached the API"
        item = next(i for i in items if i["people_count"] == 1)
        assert item["camera_id"] == 11 and item["table_id"] == 12
        hb = body(api.calls("POST", "/heartbeat")[0])
        assert hb["cameras"][0]["id"] == 11
    finally:
        agent.stop()
        worker.join(timeout=3)
    assert not worker.is_alive()
