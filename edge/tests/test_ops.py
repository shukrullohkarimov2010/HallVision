from __future__ import annotations

from pathlib import Path
from typing import Any

import pytest

from fake_api import FakeApi, ok
from hallvision_edge.adaptive import AdaptiveFps, budget_caps
from hallvision_edge.calibrate import run_calibration
from hallvision_edge.capture import FileSource
from hallvision_edge.cli import main
from hallvision_edge.clock import FakeClock
from hallvision_edge.config import CameraConfig, EdgeConfig, RoiConfig, VenueSettings
from hallvision_edge.detect import FakeDetector
from hallvision_edge.selftest import Check, has_failures, render, run_selftest
from hallvision_edge.state import DeviceState, StateStore
from synth import BLUE, GREEN, draw_box, make_video

ROI_A = [(0.1, 0.3), (0.4, 0.3), (0.4, 0.8), (0.1, 0.8)]
ROI_B = [(0.6, 0.3), (0.9, 0.3), (0.9, 0.8), (0.6, 0.8)]
PERSON_A = (0.15, 0.35, 0.3, 0.75)
CUP_A = (0.3, 0.55, 0.36, 0.65)


# --- adaptive FPS ---------------------------------------------------------------------------------
def test_budget_caps_lower_the_busiest_camera_first() -> None:
    assert budget_caps({1: 3, 2: 3, 3: 3}, 24) == {1: 3, 2: 3, 3: 3}
    assert budget_caps({1: 5, 2: 3, 3: 3}, 9) == {1: 3, 2: 3, 3: 3}
    assert budget_caps({1: 3, 2: 3, 3: 3}, 6) == {1: 2, 2: 2, 3: 2}
    assert budget_caps({1: 3, 2: 3}, 1) == {1: 1, 2: 1}  # never below 1 fps per camera


class Adapter:
    def __init__(self, clock: FakeClock, budget: int = 24) -> None:
        self.clock = clock
        self.calls: list[tuple[int, int]] = []
        self.fps = AdaptiveFps(lambda c, f: self.calls.append((c, f)), budget, clock)

    def feed(self, latency: float, n: int = 5) -> None:
        for _ in range(n):
            self.fps.observe(latency)
            self.clock.advance(0.1)


def test_slow_inference_lowers_fps_by_one_down_to_one(clock: FakeClock) -> None:
    a = Adapter(clock)
    a.fps.set_cameras({1: 3, 2: 3})  # 6 fps in total -> 167 ms budget per frame
    assert a.fps.current == {1: 3, 2: 3}
    a.feed(0.100)  # 60 % of the interval: nothing happens
    assert a.fps.evaluate() is False
    a.feed(0.200)  # > 80 %: both cameras 3 -> 2
    assert a.fps.evaluate() is True and a.fps.current == {1: 2, 2: 2}
    a.feed(0.300)  # still too slow for 4 fps in total: 2 -> 1
    assert a.fps.evaluate() is True and a.fps.current == {1: 1, 2: 1}
    a.feed(1.0)
    assert a.fps.evaluate() is False and a.fps.current == {1: 1, 2: 1}  # the floor
    assert (1, 2) in a.calls and (2, 1) in a.calls


def test_fps_is_raised_after_60_seconds_below_half_of_the_interval(clock: FakeClock) -> None:
    a = Adapter(clock)
    a.fps.set_cameras({1: 3})
    a.feed(0.5)
    a.fps.evaluate()
    a.feed(0.5)
    a.fps.evaluate()
    assert a.fps.current == {1: 1}
    a.feed(0.05)
    assert a.fps.evaluate() is False  # calm period just started
    for _ in range(5):
        a.clock.advance(10)
        a.feed(0.05, 4)
        a.fps.evaluate()
    assert a.fps.current == {1: 1}  # 50 s of calm: not yet
    a.clock.advance(15)
    a.feed(0.05, 4)
    assert a.fps.evaluate() is True and a.fps.current == {1: 2}
    for _ in range(14):  # another minute -> back to the configured 3, never above
        a.clock.advance(10)
        a.feed(0.02, 4)
        a.fps.evaluate()
    assert a.fps.current == {1: 3}


def test_a_latency_spike_inside_the_band_resets_the_calm_timer(clock: FakeClock) -> None:
    a = Adapter(clock)
    a.fps.set_cameras({1: 3})
    a.feed(0.5)
    a.fps.evaluate()  # -> 2
    a.feed(0.01)
    a.fps.evaluate()
    a.clock.advance(40)
    a.feed(0.20, 4)  # 200 ms at 2 fps (interval 500 ms) = 40 %: still calm, timer keeps running
    a.fps.evaluate()
    a.clock.advance(30)
    a.feed(0.35, 4)  # 70 %: in the dead band -> timer reset, no increase
    assert a.fps.evaluate() is False and a.fps.current == {1: 2}


def test_budget_applies_when_cameras_are_configured(clock: FakeClock) -> None:
    a = Adapter(clock, budget=6)
    a.fps.set_cameras({1: 3, 2: 3, 3: 3})
    assert a.fps.current == {1: 2, 2: 2, 3: 2}
    assert sorted(a.calls) == [(1, 2), (2, 2), (3, 2)]


# --- selftest -------------------------------------------------------------------------------------
def camera(video: Path | str, cam_id: int = 11, fps: int = 3) -> CameraConfig:
    return CameraConfig(
        id=cam_id,
        name=f"Cam {cam_id}",
        source_type="file",
        file_path=str(video),
        fps_target=fps,
        rois=[RoiConfig(table_id=12, polygon=ROI_A), RoiConfig(table_id=13, polygon=ROI_B)],
    )


def make_config(*cameras: CameraConfig) -> EdgeConfig:
    return EdgeConfig(config_version=3, venue={"id": 1}, cameras=list(cameras))


def test_selftest_passes_on_a_dev_stand(tmp_path: Path, clock: FakeClock) -> None:
    video = make_video(tmp_path / "hall.mp4", seconds=3, fps=6)
    config = make_config(camera(video))
    checks = run_selftest(
        config,
        Check("api", "ok", "config_version=3"),
        tmp_path,
        lambda spec: (FakeDetector.constant([]), None),
        lambda cam: FileSource(cam.file_path or "", loop=True, clock=clock),
        clock,
        camera_seconds=2.0,
    )
    assert not has_failures(checks)
    cam = next(c for c in checks if c.name.startswith("camera"))
    assert "320x240" in cam.detail and "fps measured" in cam.detail
    assert cam.status == "warn"  # a 320x240 synthetic stream is below 720p
    assert next(c for c in checks if c.name == "model").status == "ok"
    assert render(checks).splitlines()[-1].startswith("selftest:")


def test_selftest_fails_on_unreachable_camera_missing_model_or_api(
    tmp_path: Path, clock: FakeClock
) -> None:
    config = make_config(camera(tmp_path / "missing.mp4"))
    checks = run_selftest(
        config,
        Check("api", "ok", ""),
        tmp_path,
        lambda spec: (None, "model not found"),
        lambda cam: FileSource(cam.file_path or "", clock=clock),
        clock,
        camera_seconds=1.0,
    )
    by_name = {c.name.split(" ")[0]: c for c in checks}
    assert by_name["camera"].status == "fail" and by_name["model"].status == "fail"
    assert has_failures(checks)
    offline = run_selftest(
        None, Check("api", "fail", "no cloud"), tmp_path, lambda s: (None, None),
        lambda c: FileSource(""), clock,
    )  # fmt: skip
    assert has_failures(offline)


def test_cli_selftest_exit_codes(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch, clock: FakeClock
) -> None:
    video = make_video(tmp_path / "hall.mp4", seconds=3, fps=6)
    body: dict[str, Any] = {
        "config_version": 3,
        "venue": {"id": 1, "timezone": "UTC"},
        "cameras": [{"id": 11, "name": "Hall", "source_type": "file", "file_path": str(video),
                     "fps_target": 3, "rois": [], "areas": []}],
    }  # fmt: skip
    api = FakeApi(clock)
    api.on("GET", "/config", lambda r: ok(body))
    monkeypatch.setenv("HV_DATA_DIR", str(tmp_path / "data"))
    monkeypatch.setattr("hallvision_edge.selftest.CAMERA_SECONDS", 1.0)
    assert main(["selftest"]) == 1  # not activated, nothing cached
    StateStore(tmp_path / "data").save_device(DeviceState(5, "hv_5_tok"))
    monkeypatch.setattr("hallvision_edge.cli.make_api", lambda settings, token: api.client(token))
    monkeypatch.setattr(
        "hallvision_edge.detect.load_detector", lambda spec, store, providers: (None, "no model")
    )
    assert main(["selftest"]) == 1  # the model is missing
    monkeypatch.setattr(
        "hallvision_edge.detect.load_detector",
        lambda spec, store, providers: (FakeDetector.constant([]), None),
    )
    assert main(["selftest"]) == 0


# --- calibrate ------------------------------------------------------------------------------------
def calibration_video(tmp_path: Path) -> Path:
    def painter(t: float, img: Any) -> None:
        if t >= 4:  # people leave table A after 4 s; the cup stays
            draw_box(img, CUP_A, BLUE)
            return
        draw_box(img, PERSON_A, GREEN)

    return make_video(tmp_path / "pilot.mp4", seconds=8, fps=6, painter=painter)


def test_calibrate_reports_every_roi(tmp_path: Path, clock: FakeClock) -> None:
    video = calibration_video(tmp_path)
    source = FileSource(video, loop=False, speed=1000.0, clock=clock)
    report = run_calibration(
        camera(video), VenueSettings(), FakeDetector.color_markers(), source, seconds=8,
        clock=clock, source_fps=6,
    )  # fmt: skip
    a, b = report.rois
    assert (a.table_id, b.table_id) == (12, 13)
    assert 8 <= report.frames <= 25
    assert 0.35 <= a.people_frames / a.frames <= 0.65
    assert a.tableware_frames > 0 and a.tableware_frames < a.frames
    assert a.avg_conf is not None and a.avg_conf > 0.5 and a.warnings() == []
    assert b.people_frames == 0 and any("no people" in w for w in b.warnings())
    assert any("never detected" in w for w in b.warnings())
    text = report.render()
    assert "table" in text.splitlines()[1] and "12" in text and "13" in text
    assert "no people in the ROI" in text


def test_calibrate_flags_tiny_and_huge_rois() -> None:
    from hallvision_edge.calibrate import RoiStats

    assert any("very small" in w for w in RoiStats(1, 0.002, frames=5).warnings())
    assert any("very large" in w for w in RoiStats(1, 0.5, frames=5).warnings())


def test_cli_calibrate_on_a_recorded_video(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch, clock: FakeClock,
    capsys: pytest.CaptureFixture[str],
) -> None:  # fmt: skip
    video = calibration_video(tmp_path)
    store = StateStore(tmp_path / "data")
    store.save_config(
        {"data": {"config_version": 1, "venue": {"id": 1},
                  "cameras": [camera(video).model_dump(mode="json")]}},
        '"1"',
    )  # fmt: skip
    monkeypatch.setenv("HV_DATA_DIR", str(tmp_path / "data"))
    monkeypatch.setattr(
        "hallvision_edge.detect.load_detector",
        lambda spec, store, providers: (FakeDetector.color_markers(), None),
    )
    assert main(["calibrate", "--camera", "11", "--seconds", "8", "--video", str(video)]) == 0
    out = capsys.readouterr().out
    assert "camera 11:" in out and "people%" in out
    assert main(["calibrate", "--camera", "99", "--video", str(video)]) == 1


def test_logs_command_reads_the_log_file(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch, capsys: pytest.CaptureFixture[str]
) -> None:
    monkeypatch.setenv("HV_DATA_DIR", str(tmp_path))
    assert main(["logs", "--tail"]) == 1
    (tmp_path / "logs").mkdir()
    (tmp_path / "logs" / "edge.log").write_text("\n".join(f"line {i}" for i in range(300)))
    assert main(["logs", "--tail", "-n", "3"]) == 0
    assert capsys.readouterr().out.strip().splitlines() == ["line 297", "line 298", "line 299"]


def test_log_file_receives_redacted_lines(tmp_path: Path) -> None:
    import structlog

    from hallvision_edge.logging_setup import configure_logging

    log_file = tmp_path / "logs" / "edge.log"
    configure_logging("INFO", log_file)
    structlog.get_logger("t").info("camera_opened", source="rtsp://admin:s3cret@10.0.0.5/s1")
    text = log_file.read_text(encoding="utf-8")
    assert "camera_opened" in text and "s3cret" not in text and "rtsp://***@10.0.0.5/s1" in text
    configure_logging("INFO")  # restore the default sink for the other tests
