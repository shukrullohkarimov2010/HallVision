from __future__ import annotations

import json
import stat
import sys
from pathlib import Path
from typing import Any

import httpx
import jsonschema
import pytest

from fake_api import FakeApi, body, error, ok
from hallvision_edge.api_client import ApiError, DeviceRejected
from hallvision_edge.cli import main
from hallvision_edge.clock import FakeClock
from hallvision_edge.config import EdgeConfig
from hallvision_edge.state import DeviceState, StateStore

SCHEMA = Path(__file__).resolve().parents[2] / "docs" / "contracts" / "edge-config.schema.json"


def sample_config(version: int = 7) -> dict[str, Any]:
    return {
        "data": {
            "config_version": version,
            "venue": {"id": 3, "timezone": "Asia/Almaty"},
            "settings": {
                "use_tableware": True,
                "staff_detection": {
                    "mode": "both",
                    "uniform_hsv": {"h": [100, 130], "s": [80, 255], "v": [40, 255]},
                    "min_ratio": 0.25,
                },
                "smoothing_sec": 3,
                "obs_heartbeat_sec": 10,
                "clip": {"enabled": True, "pre_sec": 10, "post_sec": 10, "blur_faces": True},
            },
            "model": {
                "detector": {
                    "name": "yolox-s",
                    "version": "1.0.0",
                    "url": None,
                    "sha256": None,
                    "input": [640, 640],
                    "conf": 0.35,
                    "nms": 0.5,
                }
            },
            "cameras": [
                {
                    "id": 11,
                    "name": "Зал-1",
                    "source_type": "rtsp",
                    "url": "rtsp://user:pass@192.168.1.20:554/stream1",
                    "file_path": None,
                    "fps_target": 3,
                    "rois": [
                        {
                            "table_id": 12,
                            "polygon": [[0.1, 0.4], [0.3, 0.4], [0.3, 0.7], [0.1, 0.7]],
                        }
                    ],
                    "areas": [
                        {
                            "id": 4,
                            "type": "entrance_line",
                            "geometry": {"p1": [0.1, 0.9], "p2": [0.4, 0.9], "in_side": "left"},
                        },
                        {
                            "id": 5,
                            "type": "queue_area",
                            "geometry": {"polygon": [[0.5, 0.5], [0.9, 0.5], [0.9, 0.9]]},
                        },
                    ],
                },
                {
                    "id": 12,
                    "name": "Терраса",
                    "source_type": "file",
                    "url": None,
                    "file_path": "/data/demo/terrace.mp4",
                    "fps_target": 2,
                    "rois": [],
                    "areas": [],
                },
            ],
        }
    }


def test_sample_config_matches_contract_and_parses() -> None:
    schema = json.loads(SCHEMA.read_text(encoding="utf-8"))
    raw = sample_config()
    jsonschema.validate(raw, schema)
    cfg = EdgeConfig.from_response(raw)
    assert cfg.config_version == 7 and cfg.venue.timezone == "Asia/Almaty"
    cam = cfg.camera(11)
    assert cam is not None and cam.rois[0].table_id == 12
    assert cam.areas[0].geometry.in_side == "left"
    assert cfg.settings.staff_detection.uniform_hsv.h == (100, 130)
    assert cfg.cameras[1].file_path == "/data/demo/terrace.mp4"
    assert "pass" not in repr(cfg)  # camera credentials never in repr/logs
    with pytest.raises(jsonschema.ValidationError):
        bad = sample_config()
        bad["data"]["cameras"][0]["fps_target"] = 50
        jsonschema.validate(bad, schema)


def test_config_etag_and_304(clock: FakeClock) -> None:
    api = FakeApi(clock)

    def config(request: httpx.Request) -> httpx.Response:
        if request.headers.get("If-None-Match") == '"7"':
            return httpx.Response(304)
        return httpx.Response(200, json=sample_config(), headers={"ETag": '"7"'})

    api.on("GET", "/config", config)
    client = api.client()
    first = client.get_config()
    assert not first.not_modified and first.etag == '"7"' and first.body is not None
    second = client.get_config(first.etag)
    assert second.not_modified and second.body is None and second.etag == '"7"'


def test_retries_transient_errors_then_succeeds(clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on(
        "GET",
        "/commands",
        lambda r: error(502, "server_error"),
        lambda r: (_ for _ in ()).throw(httpx.ReadTimeout("slow")),
        lambda r: ok([{"id": 9, "type": "restart_camera", "payload": {"camera_id": 11}}]),
    )
    commands = api.client().get_commands()
    assert commands[0]["type"] == "restart_camera"
    assert len(api.calls("GET", "/commands")) == 3
    assert clock.sleeps == [0.5, 1.0]


def test_retries_give_up(clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on("GET", "/commands", lambda r: error(500, "server_error"))
    with pytest.raises(ApiError) as exc:
        api.client().get_commands()
    assert exc.value.status == 500 and exc.value.retryable
    assert len(api.calls("GET", "/commands")) == 3


def test_validation_error_not_retried(clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on("POST", "/heartbeat", lambda r: error(422, "validation_failed", {"cpu_pct": ["x"]}))
    with pytest.raises(ApiError) as exc:
        api.client().post_heartbeat({"cpu_pct": 500})
    assert exc.value.code == "validation_failed" and exc.value.details == {"cpu_pct": ["x"]}
    assert len(api.requests) == 1


@pytest.mark.parametrize(
    ("status", "code", "reason", "text"),
    [
        (401, "unauthenticated", None, "hv-edge activate"),
        (403, "device_not_activated", "disabled", "disabled"),
        (403, "device_not_activated", "subscription", "subscription"),
    ],
)
def test_device_rejected(
    clock: FakeClock, status: int, code: str, reason: str | None, text: str
) -> None:
    api = FakeApi(clock)
    api.on("GET", "/config", lambda r: error(status, code, {"reason": reason} if reason else {}))
    with pytest.raises(DeviceRejected) as exc:
        api.client().get_config()
    assert text in exc.value.human_reason
    assert len(api.requests) == 1  # never retried


def test_plain_403_is_not_device_rejection(clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on("POST", "/clips", lambda r: error(403, "forbidden", {"reason": "clips_disabled"}))
    with pytest.raises(ApiError) as exc:
        api.client().create_clip({"camera_id": 1})
    assert not isinstance(exc.value, DeviceRejected)
    assert exc.value.details["reason"] == "clips_disabled"


def test_clock_skew_from_server_time(clock: FakeClock) -> None:
    api = FakeApi(clock, skew_sec=7.5)
    api.on("GET", "/commands", lambda r: ok([]))
    client = api.client()
    client.get_commands()
    assert client.clock_skew_ms == 7500 and client.clock_skew_alert
    api.skew_sec = -0.04
    client.get_commands()
    assert client.clock_skew_ms == -40 and not client.clock_skew_alert


def test_upload_goes_without_device_token(clock: FakeClock) -> None:
    api = FakeApi(clock)
    seen: list[httpx.Request] = []

    def storage(request: httpx.Request) -> httpx.Response:
        seen.append(request)
        return httpx.Response(200)

    api.on("PUT", "*", storage)
    api.client().upload("http://minio.test/bucket/x.jpg?X-Amz-Signature=abc", b"jpeg",
                        {"Content-Type": "image/jpeg"})  # fmt: skip
    assert seen and "Authorization" not in seen[0].headers
    assert seen[0].headers["Content-Type"] == "image/jpeg"


def test_activate_without_token(clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on(
        "POST",
        "/activate",
        lambda r: ok({"device_id": 5, "device_token": "hv_5_t", "poll_interval_sec": 5,
                      "heartbeat_interval_sec": 30}),
    )  # fmt: skip
    data = api.client(token=None).activate("K7M2QXPD", "hv-edge-01", {"gpu": False})
    assert data["device_id"] == 5
    req = api.requests[0]
    assert "Authorization" not in req.headers
    assert body(req)["activation_code"] == "K7M2QXPD" and body(req)["agent_version"]


def test_state_store_device_and_config(tmp_path: Path) -> None:
    store = StateStore(tmp_path)
    assert store.load_device() is None and store.load_config() == (None, None)
    store.save_device(DeviceState(5, "hv_5_secret"))
    loaded = store.load_device()
    assert loaded is not None and loaded.device_token == "hv_5_secret"
    assert "hv_5_secret" not in repr(loaded)
    if sys.platform != "win32":
        assert stat.S_IMODE(store.device_file.stat().st_mode) == 0o600
    store.save_config(sample_config(), '"7"')
    cfg, etag = store.load_config()
    assert cfg is not None and cfg.config_version == 7 and etag == '"7"'
    store.config_file.write_text("{broken", encoding="utf-8")
    assert store.load_config() == (None, None)


def test_cli_activate(tmp_path: Path, monkeypatch: pytest.MonkeyPatch, clock: FakeClock) -> None:
    api = FakeApi(clock)
    api.on(
        "POST",
        "/activate",
        lambda r: ok({"device_id": 5, "device_token": "hv_5_tok", "poll_interval_sec": 5,
                      "heartbeat_interval_sec": 30})
        if body(r)["activation_code"] == "K7M2QXPD"
        else error(422, "invalid_activation_code"),
    )  # fmt: skip
    monkeypatch.setenv("HV_DATA_DIR", str(tmp_path))
    monkeypatch.setattr("hallvision_edge.cli.make_api", lambda settings, token: api.client(token))
    assert main(["activate", "--code", "WRONG123"]) == 1
    assert main(["activate", "--code", "K7M2QXPD"]) == 0
    state = StateStore(tmp_path).load_device()
    assert state is not None and state.device_id == 5
