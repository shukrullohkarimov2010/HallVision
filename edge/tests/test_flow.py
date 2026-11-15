from __future__ import annotations

from pathlib import Path

import numpy as np

from hallvision_edge.capture import CaptureWorker, FileSource
from hallvision_edge.clock import FakeClock, iso_utc
from hallvision_edge.config import AreaConfig, CameraConfig, VenueSettings
from hallvision_edge.detect import FakeDetector
from hallvision_edge.flow import FlowAggregator, LineCounter, QueueCounter, bucket_start_of
from hallvision_edge.outbox import Outbox
from hallvision_edge.pipeline import CameraProcessor, InferenceWorker
from hallvision_edge.track.bytetrack import Track
from synth import GREEN, draw_box, make_video

P1, P2 = (0.1, 0.5), (0.9, 0.5)  # horizontal line; in_side "left" = above the line on screen
T0 = 1_763_215_200.0  # a minute boundary (divisible by 60)


def track(tid: int, x: float, y: float, staff: bool = False) -> Track:
    """A track whose anchor point is exactly (x, y)."""
    t = Track(tid, (x - 0.02, y - 0.15, x + 0.02, y + 0.05), 0.9)
    t.is_staff = staff
    return t


def walk(
    counter: LineCounter, tid: int, ys: list[float], t0: float = T0, dt: float = 1 / 3
) -> tuple[int, int]:
    n_in = n_out = 0
    for i, y in enumerate(ys):
        a, b = counter.update(t0 + i * dt, [track(tid, 0.5, y)])
        n_in += a
        n_out += b
    return n_in, n_out


UP = [0.80, 0.74, 0.68, 0.62, 0.56, 0.52, 0.48, 0.44, 0.40, 0.36]  # crosses the line upwards
DOWN = list(reversed(UP))


# --- line counter -------------------------------------------------------------------------------
def test_line_crossing_in_both_directions() -> None:
    counter = LineCounter(4, P1, P2, "left")
    assert walk(counter, 1, UP) == (1, 0)
    assert walk(counter, 2, DOWN, t0=T0 + 100) == (0, 1)


def test_in_side_right_swaps_directions() -> None:
    counter = LineCounter(4, P1, P2, "right")
    assert walk(counter, 1, UP) == (0, 1)
    assert walk(counter, 2, DOWN, t0=T0 + 100) == (1, 0)


def test_same_track_is_not_counted_twice_within_five_seconds() -> None:
    counter = LineCounter(4, P1, P2, "left")
    # jitter around the line: up, down, up within 2 seconds -> only the first crossing counts
    ys = [0.7, 0.65, 0.6, 0.56, 0.52, 0.48, 0.52, 0.48, 0.52, 0.48]
    assert walk(counter, 1, ys) == (1, 0)


def test_track_can_be_counted_again_after_cooldown() -> None:
    counter = LineCounter(4, P1, P2, "left")
    assert walk(counter, 1, UP) == (1, 0)
    # same track id walks back after > 5 s
    assert walk(counter, 1, DOWN, t0=T0 + 10) == (0, 1)


def test_young_track_and_jumping_track_are_ignored() -> None:
    counter = LineCounter(4, P1, P2, "left")
    assert walk(counter, 1, [0.6, 0.55, 0.45, 0.4]) == (0, 0)  # lived only 3 frames before crossing
    # 0.45 jump in one frame (> 0.2 of the frame): ID switch protection
    assert walk(counter, 2, [0.9, 0.88, 0.86, 0.84, 0.82, 0.4, 0.38], t0=T0 + 100) == (0, 0)


def test_track_on_the_line_does_not_count_until_it_leaves() -> None:
    counter = LineCounter(4, P1, P2, "left")
    assert walk(counter, 1, [0.7, 0.66, 0.62, 0.58, 0.5, 0.5, 0.5, 0.46, 0.42]) == (1, 0)


def test_several_tracks_counted_independently() -> None:
    counter = LineCounter(4, P1, P2, "left")
    n_in = n_out = 0
    for i in range(len(UP)):
        a, b = counter.update(T0 + i / 3, [track(1, 0.3, UP[i]), track(2, 0.7, DOWN[i])])
        n_in, n_out = n_in + a, n_out + b
    assert (n_in, n_out) == (1, 1)


# --- queue --------------------------------------------------------------------------------------
def test_queue_samples_every_fps_frames_and_skips_staff() -> None:
    queue = QueueCounter(5, [(0.5, 0.5), (0.9, 0.5), (0.9, 0.9), (0.5, 0.9)], fps=3)
    tracks = [track(1, 0.6, 0.7), track(2, 0.7, 0.8), track(3, 0.8, 0.6, staff=True),
              track(4, 0.2, 0.2)]  # fmt: skip
    samples = [queue.update(tracks) for _ in range(6)]
    assert samples == [None, None, 2, None, None, 2]


# --- aggregator ---------------------------------------------------------------------------------
def area(area_id: int, kind: str, **geometry: object) -> AreaConfig:
    return AreaConfig.model_validate({"id": area_id, "type": kind, "geometry": geometry})


def camera_with_areas() -> CameraConfig:
    return CameraConfig(
        id=11,
        name="Hall",
        source_type="file",
        file_path="x.mp4",
        areas=[
            area(4, "entrance_line", p1=list(P1), p2=list(P2), in_side="left"),
            area(5, "queue_area", polygon=[[0.5, 0.6], [0.9, 0.6], [0.9, 0.95], [0.5, 0.95]]),
            area(6, "ignore_area", polygon=[[0.0, 0.0], [0.1, 0.0], [0.1, 0.1]]),
        ],
    )


def test_aggregator_minute_buckets() -> None:
    agg = FlowAggregator.from_camera(camera_with_areas(), fps=3)
    assert [len(c.polygon) for c in agg.queues] == [4] and len(agg.lines) == 1
    done: list[dict[str, object]] = []
    # minute 1: one person walks in through the line and then stands in the queue zone
    for i in range(30):
        y = UP[i] if i < len(UP) else 0.3
        done += agg.update(T0 + i / 3, [track(1, 0.7, y)])
    assert done == []  # the minute is not over yet
    for i in range(9):  # queue zone: 3 people, 3 samples (every 3rd frame)
        agg.update(T0 + 30 + i / 3, [track(k, 0.5 + 0.1 * k, 0.8) for k in (2, 3, 4)])
    done = agg.update(T0 + 61, [track(1, 0.7, 0.3)])  # next minute starts
    by_area = {d["area_id"]: d for d in done}
    start = iso_utc(T0, millis=False)
    assert start.endswith("Z") and all(d["bucket_start"] == start for d in done)
    assert set(by_area) == {None, 4, 5}
    line = by_area[4]
    assert (line["in"], line["out"], line["camera_id"]) == (1, 0, 11)
    present = by_area[None]
    assert present["present_max"] == 3 and 1.0 < float(present["present_avg"]) < 3.0  # type: ignore[arg-type]
    queue = by_area[5]
    assert queue["queue_max"] == 3 and queue["queue_avg"] is not None
    assert set(present) == {"camera_id", "area_id", "bucket_start", "in", "out", "present_avg",
                            "present_max", "queue_avg", "queue_max"}  # fmt: skip
    # the second minute is still open; flush emits the partial bucket
    partial = agg.flush()
    assert partial and partial[0]["bucket_start"] == iso_utc(T0 + 60, millis=False)
    assert agg.flush() == []


def test_tick_closes_bucket_without_frames() -> None:
    agg = FlowAggregator.from_camera(camera_with_areas(), fps=3)
    agg.update(T0 + 5, [track(1, 0.7, 0.8)])
    assert agg.tick(T0 + 30) == []
    assert len(agg.tick(T0 + 61)) == 2  # present + entrance line (queue had no sample)
    assert agg.tick(T0 + 200) == []


def test_bucket_start_rounding() -> None:
    assert bucket_start_of(T0 + 59.9) == int(T0)
    assert bucket_start_of(T0 + 60) == int(T0) + 60


# --- pipeline on synthetic video ----------------------------------------------------------------
def test_pipeline_counts_person_crossing_entrance(tmp_path: Path) -> None:
    clock = FakeClock(start=T0)

    def painter(t: float, img: np.ndarray) -> None:
        if 1.0 <= t < 9.0:  # walks from the bottom to the top through the line at 0.5
            y = 0.85 - (t - 1.0) * 0.07
            draw_box(img, (0.46, y - 0.2, 0.54, y + 0.1), GREEN)

    video = make_video(tmp_path / "door.mp4", seconds=11, fps=6, painter=painter)
    camera = CameraConfig(
        id=11,
        name="Door",
        source_type="file",
        file_path=str(video),
        fps_target=3,
        areas=[area(4, "entrance_line", p1=list(P1), p2=list(P2), in_side="left")],
    )
    processor = CameraProcessor(camera, VenueSettings())
    outbox = Outbox(tmp_path / "outbox.db", clock=clock)
    capture = CaptureWorker(
        11, lambda: FileSource(video, loop=False, clock=clock), camera.fps_target, clock=clock
    )
    inference = InferenceWorker(FakeDetector.color_markers(), outbox, clock=clock)
    inference.set_cameras([(capture, processor)])
    while clock.time() - T0 < 10.5:
        if capture.step() is not None:
            assert inference.step()
    inference.flush_flow()
    items = [i.payload for i in outbox.due("flow", 50, now=clock.time() + 1)]
    line = [i for i in items if i["area_id"] == 4]
    assert len(line) == 1 and (line[0]["in"], line[0]["out"]) == (1, 0)
    present = [i for i in items if i["area_id"] is None]
    assert len(present) == 1 and present[0]["present_max"] == 1
    assert present[0]["bucket_start"] == iso_utc(T0, millis=False)


def test_flow_buckets_are_posted_to_flow_endpoint(tmp_path: Path) -> None:
    from fake_api import FakeApi, body, ok
    from hallvision_edge.sender import OutboxSender

    clock = FakeClock(start=T0)
    outbox = Outbox(tmp_path / "o.db", clock=clock)
    agg = FlowAggregator.from_camera(camera_with_areas(), fps=3)
    agg.update(T0 + 1, [track(1, 0.7, 0.8)])
    for bucket in agg.flush():
        key = f"flow:{bucket['camera_id']}:{bucket['area_id']}:{bucket['bucket_start']}"
        outbox.put("flow", bucket, uuid=key)
    api = FakeApi(clock)
    api.on("POST", "/flow", lambda r: ok({"accepted": len(body(r)["items"])}))
    report = OutboxSender(outbox, api.client(), clock=clock).send_once()
    assert report.sent == 2 and outbox.size("flow") == 0
    posted = body(api.calls("POST", "/flow")[0])["items"]
    assert {i["bucket_start"] for i in posted} == {iso_utc(T0, millis=False)}
    assert all("in" in i and "out" in i and "queue_max" in i for i in posted)
