from __future__ import annotations

from pathlib import Path
from typing import Any

import numpy as np
import pytest

from hallvision_edge.capture import (
    CaptureWorker,
    FileSource,
    Frame,
    FrameRing,
    FrameSource,
    LatestQueue,
    RtspSource,
    SourceError,
    make_source,
)
from hallvision_edge.capture import sources as sources_mod
from hallvision_edge.clock import FakeClock
from hallvision_edge.config import CameraConfig
from synth import blank, make_video


@pytest.fixture
def video20(tmp_path: Path) -> Path:
    return make_video(tmp_path / "v20.mp4", seconds=2.0, fps=20)


def test_file_source_plays_at_real_speed(video20: Path, clock: FakeClock) -> None:
    src = FileSource(video20, clock=clock)
    src.open()
    start = clock.monotonic()
    for _ in range(40):
        assert src.read() is not None
    assert clock.monotonic() - start == pytest.approx(39 / 20, abs=0.01)
    assert src.resolution == (320, 240)
    src.close()


def test_file_source_speed_multiplier_and_loop(video20: Path, clock: FakeClock) -> None:
    src = FileSource(video20, speed=2.0, clock=clock)
    src.open()
    start = clock.monotonic()
    for _ in range(100):  # 2.5 passes over a 40-frame file
        assert src.read() is not None
    assert clock.monotonic() - start == pytest.approx(99 / 40, abs=0.01)


def test_file_source_without_loop_ends(video20: Path, clock: FakeClock) -> None:
    src = FileSource(video20, loop=False, clock=clock)
    src.open()
    frames = 0
    while src.read() is not None:
        frames += 1
    assert frames == 40


def test_missing_file_raises(tmp_path: Path, clock: FakeClock) -> None:
    with pytest.raises(SourceError):
        FileSource(tmp_path / "nope.mp4", clock=clock).open()


def test_worker_emits_frames_at_fps_target(video20: Path, clock: FakeClock) -> None:
    worker = CaptureWorker(11, lambda: FileSource(video20, clock=clock), fps_target=5, clock=clock)
    ring = FrameRing(seconds=5, max_frames=500)
    worker.add_sink(ring)
    emitted: list[Frame] = []
    start = clock.monotonic()
    while clock.monotonic() - start < 4.0:
        frame = worker.step()
        if frame is not None:
            emitted.append(frame)
    # 4 s at 5 fps -> ~20 frames; every decoded frame (20 fps) goes to the ring buffer
    assert 19 <= len(emitted) <= 21
    assert worker.measured_fps() == pytest.approx(5.0, abs=0.3)
    assert len(ring) >= 79
    assert worker.stats().status == "online"
    # the inference queue keeps only the two newest frames
    assert len(worker.queue) == 2
    newest = worker.queue.get_nowait()
    assert newest is not None and newest.camera_id == 11


def test_adaptive_fps_lowers_rate(video20: Path, clock: FakeClock) -> None:
    worker = CaptureWorker(1, lambda: FileSource(video20, clock=clock), fps_target=5, clock=clock)
    worker.set_fps(2)
    count = 0
    start = clock.monotonic()
    while clock.monotonic() - start < 5.0:
        if worker.step() is not None:
            count += 1
    assert 9 <= count <= 11
    worker.set_fps(50)  # never above the configured target
    assert worker.fps_current == 5


class ScriptedSource(FrameSource):
    """open() outcomes and number of frames before the stream breaks."""

    def __init__(self, fail_open: bool, frames: int, clock: FakeClock | None = None) -> None:
        self.clock = clock
        self.fail_open = fail_open
        self.frames = frames
        self.closed = False

    @property
    def description(self) -> str:
        return "scripted"

    def open(self) -> None:
        if self.fail_open:
            raise SourceError("connection refused")

    def read(self) -> np.ndarray | None:
        if self.frames <= 0:
            return None
        self.frames -= 1
        if self.clock is not None:
            self.clock.advance(0.01)  # a frame takes 10 ms to arrive
        return blank()

    def close(self) -> None:
        self.closed = True


def test_worker_reconnects_with_backoff(clock: FakeClock) -> None:
    plan = [
        ScriptedSource(False, 3, clock),  # works, then the stream breaks
        ScriptedSource(True, 0),  # reconnect fails
        ScriptedSource(True, 0),  # fails again
        ScriptedSource(False, 1000, clock),  # back online
    ]
    made: list[ScriptedSource] = []

    def factory() -> FrameSource:
        src = plan[min(len(made), len(plan) - 1)]
        made.append(src)
        return src

    worker = CaptureWorker(5, factory, fps_target=1000, clock=clock)
    frames = [worker.step() for _ in range(12)]
    assert sum(f is not None for f in frames[:3]) == 3
    assert clock.sleeps[:3] == [1, 2, 4]
    assert plan[0].closed
    assert worker.reconnects == 1
    assert frames[-1] is not None
    # after a successful frame the backoff restarts from 1 s
    plan[3].frames = 0
    worker.step()
    assert clock.sleeps[-1] == 1


def test_backoff_caps_at_30_seconds(clock: FakeClock) -> None:
    worker = CaptureWorker(5, lambda: ScriptedSource(True, 0), fps_target=3, clock=clock)
    for _ in range(9):
        worker.step()
    assert clock.sleeps == [1, 2, 4, 8, 15, 30, 30, 30, 30]
    stats = worker.stats()
    assert stats.status == "offline" and stats.last_frame_at is None


def test_restart_request_reopens_source(clock: FakeClock) -> None:
    made: list[ScriptedSource] = []

    def factory() -> FrameSource:
        made.append(ScriptedSource(False, 100))
        return made[-1]

    worker = CaptureWorker(5, factory, fps_target=1000, clock=clock)
    worker.step()
    worker.request_restart()
    worker.step()
    assert len(made) == 2 and made[0].closed


def test_worker_thread_stops(video20: Path) -> None:
    worker = CaptureWorker(3, lambda: FileSource(video20, speed=10.0), fps_target=3)
    worker.start()
    worker.stop()
    worker.join(timeout=5)
    assert not worker.is_alive()


def test_stale_camera(clock: FakeClock) -> None:
    worker = CaptureWorker(5, lambda: ScriptedSource(False, 1), fps_target=3, clock=clock)
    worker.step()
    assert not worker.is_stale()
    clock.advance(11)
    assert worker.is_stale()
    assert worker.stats().status == "offline"


def test_latest_queue_drops_oldest() -> None:
    q = LatestQueue(2)
    for i in range(5):
        q.put(Frame(1, float(i), blank()))
    assert q.dropped == 3
    first = q.get_nowait()
    assert first is not None and first.ts == 3.0


def test_frame_ring_keeps_recent_frames() -> None:
    ring = FrameRing(seconds=2.0, max_frames=100)
    for i in range(50):
        ring.push(Frame(1, i * 0.1, blank()))
    assert len(ring) == 21  # 2.0 s window at 10 fps, both ends included
    latest = ring.latest()
    assert latest is not None and latest.ts == pytest.approx(4.9)
    assert len(ring.between(4.0, 4.45)) == 5


def test_rtsp_errors_never_contain_password(monkeypatch: pytest.MonkeyPatch) -> None:
    class ClosedCapture:
        def __init__(self, *args: Any) -> None:
            pass

        def isOpened(self) -> bool:  # noqa: N802 (OpenCV API)
            return False

        def release(self) -> None:
            pass

    monkeypatch.setattr(sources_mod.cv2, "VideoCapture", ClosedCapture)
    src = RtspSource("rtsp://admin:s3cret@10.0.0.5:554/stream1")
    with pytest.raises(SourceError) as exc:
        src.open()
    assert "s3cret" not in str(exc.value)
    assert "s3cret" not in src.description


def test_make_source_and_safe_url() -> None:
    cam = CameraConfig(
        id=1, name="c", source_type="rtsp", url="rtsp://u:p@h/s", fps_target=3, rois=[], areas=[]
    )
    assert isinstance(make_source(cam), RtspSource)
    assert "p@" not in cam.safe_url and "p@" not in repr(cam)
    file_cam = CameraConfig(id=2, name="f", source_type="file", file_path="/x.mp4")
    assert isinstance(make_source(file_cam), FileSource)
    with pytest.raises(SourceError):
        make_source(CameraConfig(id=3, name="e", source_type="file"))
