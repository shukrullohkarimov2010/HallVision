from __future__ import annotations

from pathlib import Path

import pytest

from hallvision_edge.capture import CaptureWorker, FileSource
from hallvision_edge.clock import FakeClock, parse_iso
from hallvision_edge.config import CameraConfig, RoiConfig, VenueSettings
from hallvision_edge.detect import FakeDetector
from hallvision_edge.observe import ObservationEmitter, RoiSample, TableSmoother
from hallvision_edge.outbox import Outbox
from hallvision_edge.pipeline import CameraProcessor, InferenceWorker
from synth import make_video, scenario_painter


def s(ts: float, people: int, staff: int = 0, tw: bool = False, conf: float = 0.9) -> RoiSample:
    return RoiSample(ts, people, staff, tw, conf)


# --- smoothing ----------------------------------------------------------------------------------
def test_median_and_majority() -> None:
    sm = TableSmoother(3.0)
    for i, (p, st, tw) in enumerate([(2, 1, True), (3, 1, False), (3, 0, True), (9, 1, True)]):
        sm.add(s(i * 0.5, p, st, tw))
    state = sm.state()
    assert state is not None
    assert state.people_count == 3  # median(2,3,3,9) = 3; the outlier 9 is ignored
    assert state.staff_count == 1  # median(1,1,0,1) = 1
    assert state.tableware is True  # 3 of 4 frames
    assert state.occurred_at == pytest.approx(0.75)  # middle of the window
    assert state.confidence == pytest.approx(0.9)


def test_even_window_rounding_rules() -> None:
    sm = TableSmoother(3.0)
    for i, (p, st, tw) in enumerate([(2, 0, True), (3, 1, False)]):
        sm.add(s(i, p, st, tw))
    state = sm.state()
    assert state is not None
    assert state.people_count == 3  # median 2.5 -> upper median
    assert state.staff_count == 0  # median 0.5 -> lower median (rounded down)
    assert state.tableware is True  # exactly 50% counts as majority


def test_window_drops_old_samples_and_staff_never_exceeds_people() -> None:
    sm = TableSmoother(3.0)
    sm.add(s(0.0, 4, 4))
    sm.add(s(5.0, 0, 0))
    assert len(sm) == 1
    state = sm.state()
    assert state is not None and state.people_count == 0
    sm2 = TableSmoother(3.0)
    for i, (p, st) in enumerate([(0, 1), (1, 1), (0, 1)]):
        sm2.add(s(i, p, st))
    st2 = sm2.state()
    assert st2 is not None and (st2.people_count, st2.staff_count) == (0, 0)
    assert TableSmoother().state() is None


# --- emitter ------------------------------------------------------------------------------------
def test_emitter_sends_on_change_and_heartbeat() -> None:
    em = ObservationEmitter(11, [12], smoothing_sec=3, obs_heartbeat_sec=10)
    sent: list[tuple[float, int]] = []
    t = 0.0
    while t < 30.0:
        people = 2 if 5.0 <= t < 18.0 else 0
        em.add(12, s(t, people))
        for obs in em.collect(t):
            sent.append((t, obs["people_count"]))
        t = round(t + 1 / 3, 6)
    # first sample, change to 2 (once the median flips), heartbeat 10 s later, change back to 0
    assert [p for _, p in sent] == [0, 2, 2, 0]
    change = sent[1][0]
    assert 5.0 < change < 7.0
    assert sent[2][0] == pytest.approx(change + 10.0, abs=0.34)  # within one frame
    assert 18.0 < sent[3][0] < 21.0


def test_emitter_heartbeat_without_changes() -> None:
    em = ObservationEmitter(11, [12], smoothing_sec=3, obs_heartbeat_sec=10)
    times = []
    for i in range(70):  # 23 s at 3 fps, nobody at the table
        t = i / 3
        em.add(12, s(t, 0))
        times += [t for _ in em.collect(t)]
    assert times == pytest.approx([0.0, 10.0, 20.0], abs=0.01)


def test_emitter_item_format() -> None:
    em = ObservationEmitter(11, [12])
    em.add(12, s(1_763_215_200.4, 3, 0, True, 0.91))
    [item] = em.collect(1_763_215_200.4)
    assert set(item) == {
        "uuid", "camera_id", "table_id", "occurred_at", "people_count", "staff_count",
        "tableware", "confidence", "occluded",
    }  # fmt: skip
    assert item["camera_id"] == 11 and item["table_id"] == 12
    assert item["occurred_at"] == "2025-11-15T14:00:00.400Z"
    assert item["occluded"] is False and len(item["uuid"]) == 36
    em.add(99, s(2.0, 1))  # unknown table: ignored
    assert em.collect(1_763_215_201.0) == []


def test_emitter_reconfigure_keeps_existing_tables() -> None:
    em = ObservationEmitter(11, [12, 13])
    em.add(12, s(0.0, 1))
    assert len(em.collect(0.0)) == 1
    em.reconfigure([12, 14], 3, 10)
    assert sorted(em.table_ids) == [12, 14]
    em.add(12, s(1.0, 1))
    assert em.collect(1.0) == []  # unchanged state, heartbeat not due


# --- pipeline on FakeDetector + synthetic video -------------------------------------------------
ROI = [(0.10, 0.30), (0.45, 0.30), (0.45, 0.95), (0.10, 0.95)]
P1 = (0.12, 0.35, 0.20, 0.85)
P2 = (0.25, 0.35, 0.33, 0.85)
CUP = (0.37, 0.80, 0.42, 0.86)


def test_pipeline_guests_sit_then_leave(tmp_path: Path, clock: FakeClock) -> None:
    video = make_video(
        tmp_path / "hall.mp4",
        seconds=24,
        fps=6,
        painter=scenario_painter(
            [
                (0.0, [], []),
                (4.0, [P1, P2], []),  # guests sit down
                (7.0, [P1, P2], [CUP]),  # food served
                (13.0, [], [CUP]),  # guests left, dishes stay
                (18.0, [], []),  # table cleared
            ]
        ),
    )
    camera = CameraConfig(
        id=11,
        name="Hall",
        source_type="file",
        file_path=str(video),
        fps_target=3,
        rois=[RoiConfig(table_id=12, polygon=ROI)],
    )
    settings = VenueSettings()
    processor = CameraProcessor(camera, settings)
    outbox = Outbox(tmp_path / "outbox.db", clock=clock)
    capture = CaptureWorker(
        11, lambda: FileSource(video, loop=False, clock=clock), camera.fps_target, clock=clock
    )
    inference = InferenceWorker(FakeDetector.color_markers(), outbox, clock=clock)
    inference.set_cameras([(capture, processor)])
    start = clock.time()
    while clock.time() - start < 23.5:
        if capture.step() is not None:
            assert inference.step()
    items = [i.payload for i in outbox.due("observations", 500, now=clock.time() + 1)]
    keys = [(o["people_count"], o["staff_count"], o["tableware"]) for o in items]
    distinct = [k for i, k in enumerate(keys) if i == 0 or k != keys[i - 1]]
    assert distinct == [(0, 0, False), (2, 0, False), (2, 0, True), (0, 0, True), (0, 0, False)]
    times = [parse_iso(o["occurred_at"]) - start for o in items]
    assert times == sorted(times)
    sat = times[keys.index((2, 0, False))]
    left = times[keys.index((0, 0, True))]
    assert 4.0 <= sat <= 6.5 and 13.0 <= left <= 15.5
    assert all(o["table_id"] == 12 and o["camera_id"] == 11 for o in items)
    assert inference.frames_processed >= 68


def test_degraded_inference_sends_nothing(tmp_path: Path, clock: FakeClock) -> None:
    video = make_video(tmp_path / "v.mp4", seconds=2, fps=6)
    camera = CameraConfig(
        id=1,
        name="c",
        source_type="file",
        file_path=str(video),
        rois=[RoiConfig(table_id=2, polygon=ROI)],
    )
    outbox = Outbox(tmp_path / "o.db", clock=clock)
    capture = CaptureWorker(1, lambda: FileSource(video, clock=clock), 3, clock=clock)
    inference = InferenceWorker(None, outbox, clock=clock)
    inference.set_cameras([(capture, CameraProcessor(camera, VenueSettings()))])
    for _ in range(10):
        capture.step()
        inference.step()
    assert outbox.size() == 0


def test_ignore_area_and_person_confidence(tmp_path: Path) -> None:
    from hallvision_edge.capture import Frame
    from hallvision_edge.config import AreaConfig, AreaGeometry
    from hallvision_edge.detect import PERSON, Detection
    from synth import blank

    camera = CameraConfig(
        id=1,
        name="c",
        source_type="file",
        file_path="x",
        rois=[RoiConfig(table_id=2, polygon=ROI)],
        areas=[AreaConfig(id=5, type="ignore_area", geometry=AreaGeometry(polygon=ROI))],
    )
    proc = CameraProcessor(camera, VenueSettings())
    dets = [Detection(PERSON, 0.9, P1)]
    for i in range(3):
        result = proc.process(Frame(1, float(i), blank()), dets)
    assert result.tracks == []  # inside an ignore area
    camera2 = camera.model_copy(update={"areas": []})
    proc.reconfigure(camera2, VenueSettings(), conf_person=0.95)
    for i in range(3, 6):
        result = proc.process(Frame(1, float(i), blank()), dets)
    assert result.tracks == []  # below conf_person
