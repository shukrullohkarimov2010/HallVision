from __future__ import annotations

from pathlib import Path
from typing import Any

import cv2
import httpx
import numpy as np
import pytest

from fake_api import FakeApi, body, error, ok
from hallvision_edge.api_client import ApiClient
from hallvision_edge.capture.sources import Frame
from hallvision_edge.clips import (
    FPS,
    ClipService,
    FaceBlurrer,
    FaceDetector,
    SegmentRecorder,
    YuNetFaceDetector,
    cut_clip,
    encode_h264,
    find_ffmpeg,
)
from hallvision_edge.clips.blur import YUNET_SPEC
from hallvision_edge.clock import FakeClock, iso_utc
from hallvision_edge.config import ClipSettings
from hallvision_edge.snapshots import MAX_BYTES, encode_jpeg, upload_snapshot

CACHE = Path(__file__).resolve().parents[1] / ".cache-models"
T0 = 1_763_215_200.0
FACE = (100, 60, 60, 80)  # x, y, w, h on a 320x240 image


class OneFace(FaceDetector):
    def detect(self, image: np.ndarray) -> list[tuple[int, int, int, int]]:
        h, w = image.shape[:2]
        sx, sy = w / 320, h / 240  # the box is defined on the 320x240 frame
        x, y, bw, bh = FACE
        return [(int(x * sx), int(y * sy), int(bw * sx), int(bh * sy))]


def decode(data: bytes) -> np.ndarray:
    img = cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_COLOR)
    assert img is not None
    return np.asarray(img)


def noisy(index: int = 0, w: int = 320, h: int = 240) -> np.ndarray:
    rng = np.random.default_rng(7)
    img = rng.integers(0, 255, (h, w, 3), dtype=np.uint8)
    cv2.putText(img, str(index), (5, 20), cv2.FONT_HERSHEY_SIMPLEX, 0.6, (255, 255, 255), 2)
    return img


def fill(recorder: SegmentRecorder, clock: FakeClock, seconds: float, fps: float = 10.0) -> None:
    """Feed frames of the given source rate; the clock ends at T0 + seconds."""
    for i in range(int(seconds * fps)):
        recorder.push(Frame(1, clock.time(), noisy(i)))
        clock.advance(1 / fps)


@pytest.fixture
def recorder(tmp_path: Path, clock: FakeClock) -> SegmentRecorder:
    return SegmentRecorder(1, tmp_path / "ring" / "1", clock, retention_sec=90)


# --- ring buffer ----------------------------------------------------------------------------------
def test_segments_are_10s_5fps_640px(recorder: SegmentRecorder, clock: FakeClock) -> None:
    fill(recorder, clock, 35)
    recorder.rotate()
    segs = recorder.segments()
    assert len(segs) == 4 and all(s.path.name.startswith("seg_") for s in segs)
    assert [s.frames for s in segs[:3]] == [50, 50, 50]  # 10 s at 5 fps, from 10 fps input
    assert segs[0].start == T0 and segs[1].start == pytest.approx(T0 + 10)
    cap = cv2.VideoCapture(str(segs[0].path))
    assert int(cap.get(cv2.CAP_PROP_FRAME_WIDTH)) == 640
    assert cap.get(cv2.CAP_PROP_FPS) == pytest.approx(FPS)
    cap.release()


def test_slow_source_is_stretched_to_the_5fps_timeline(
    recorder: SegmentRecorder, clock: FakeClock
) -> None:
    fill(recorder, clock, 20, fps=3)  # a 3 fps camera: frames are repeated, time stays exact
    recorder.rotate()
    total = sum(s.frames for s in recorder.segments())
    assert 96 <= total <= 101


def test_old_segments_are_deleted(tmp_path: Path, clock: FakeClock) -> None:
    rec = SegmentRecorder(1, tmp_path / "ring", clock, retention_sec=30)
    fill(rec, clock, 60)
    rec.rotate()
    starts = [s.start - T0 for s in rec.segments()]
    assert min(starts) >= 20 and len(list((tmp_path / "ring").glob("seg_*.mp4"))) == len(starts)


def test_disabling_removes_the_footage(recorder: SegmentRecorder, clock: FakeClock) -> None:
    fill(recorder, clock, 15)
    recorder.set_enabled(False)
    assert recorder.segments() == [] and not list(recorder.directory.glob("seg_*.mp4"))
    recorder.push(Frame(1, T0 + 100, noisy()))  # ignored while disabled
    assert not list(recorder.directory.glob("seg_*.mp4"))


# --- cutting and blurring -------------------------------------------------------------------------
def test_cut_has_requested_length(
    recorder: SegmentRecorder, clock: FakeClock, tmp_path: Path
) -> None:
    fill(recorder, clock, 45)
    recorder.rotate()
    out = tmp_path / "cut.mp4"
    frames = cut_clip(recorder, T0 + 10, T0 + 30, out)
    assert abs(frames - 20 * FPS) <= 1
    cap = cv2.VideoCapture(str(out))
    assert abs(cap.get(cv2.CAP_PROP_FRAME_COUNT) - frames) <= 1
    cap.release()


def region(img: np.ndarray, box: tuple[int, int, int, int]) -> np.ndarray:
    x, y, w, h = box
    return img[y : y + h, x : x + w]


def test_face_region_is_blurred_rest_untouched() -> None:
    img = noisy(3)
    out = FaceBlurrer(OneFace())(img)
    inside = (FACE[0] + 5, FACE[1] + 5, FACE[2] - 10, FACE[3] - 10)
    assert np.abs(region(out, inside).astype(int) - region(img, inside).astype(int)).mean() > 20
    assert region(out, inside).std() < region(img, inside).std() / 3
    assert np.array_equal(out[:40], img[:40]) and np.array_equal(out[:, :60], img[:, :60])
    margin = FACE[0] - int(FACE[2] * 0.1) - 3  # 20 % wider box: pixels outside it stay the same
    assert np.array_equal(out[:, :margin], img[:, :margin])


def test_cut_clip_blurs_every_frame(
    recorder: SegmentRecorder, clock: FakeClock, tmp_path: Path
) -> None:
    fill(recorder, clock, 12)
    recorder.rotate()
    plain, blurred = tmp_path / "plain.mp4", tmp_path / "blur.mp4"
    cut_clip(recorder, T0, T0 + 8, plain)
    cut_clip(recorder, T0, T0 + 8, blurred, FaceBlurrer(OneFace()))
    box = (FACE[0] * 2, FACE[1] * 2, FACE[2] * 2, FACE[3] * 2)  # clip frames are 640 px wide
    inner = (box[0] + 10, box[1] + 10, box[2] - 20, box[3] - 20)
    caps = [cv2.VideoCapture(str(plain)), cv2.VideoCapture(str(blurred))]
    for _ in range(5):
        a, b = caps[0].read()[1], caps[1].read()[1]
        assert np.abs(region(a, inner).astype(int) - region(b, inner).astype(int)).mean() > 15
    for cap in caps:
        cap.release()


# --- ClipService ----------------------------------------------------------------------------------
class Cloud:
    def __init__(self, clock: FakeClock) -> None:
        self.api = FakeApi(clock)
        self.uploads: list[httpx.Request] = []
        self.api.on("POST", "/clips", self.create)
        self.api.on("POST", "/clips/77/complete", lambda r: ok({}))
        self.api.on("PUT", "*", self.put)

    def create(self, request: httpx.Request) -> httpx.Response:
        return ok({"clip_id": 77, "upload_url": "http://minio.test/clips/77.mp4?sig=x",
                   "headers": {"x-amz-acl": "private"}, "expires_in": 900})  # fmt: skip

    def put(self, request: httpx.Request) -> httpx.Response:
        self.uploads.append(request)
        return httpx.Response(200)

    def client(self) -> ApiClient:
        return self.api.client()


def make_service(
    cloud: Cloud,
    clock: FakeClock,
    rec: SegmentRecorder | None,
    settings: ClipSettings | None = None,
    blurrer: FaceBlurrer | None = None,
    ffmpeg: str | None = None,
) -> ClipService:
    cfg = settings or ClipSettings(enabled=True, blur_faces=False)
    return ClipService(
        cloud.client(), clock, lambda cid: rec if cid == 1 else None, lambda: cfg,
        lambda: blurrer, ffmpeg=ffmpeg,
    )  # fmt: skip


def payload(occurred: float = T0 + 25, **extra: Any) -> dict[str, Any]:
    return {"camera_id": 1, "event_uuid": "6b1e0000-0000-4000-8000-000000000000",
            "occurred_at": iso_utc(occurred), "pre_sec": 10, "post_sec": 10, **extra}  # fmt: skip


def test_capture_clip_full_chain(
    recorder: SegmentRecorder, clock: FakeClock, tmp_path: Path
) -> None:
    cloud = Cloud(clock)
    fill(recorder, clock, 38)  # the event is at +25 s, material until +35 s exists
    service = make_service(cloud, clock, recorder, ffmpeg="")
    status, result = service(payload())
    assert status == "done", result
    assert result["clip_id"] == 77 and result["duration_sec"] == 20
    created = body(cloud.api.calls("POST", "/clips")[0])
    assert created == {"camera_id": 1, "event_uuid": payload()["event_uuid"], "duration_sec": 20,
                       "faces_blurred": False, "size_bytes": result["size_bytes"]}  # fmt: skip
    assert len(cloud.api.calls("POST", "/clips/77/complete")) == 1
    put = cloud.uploads[0]
    assert "Authorization" not in put.headers and put.headers["x-amz-acl"] == "private"
    assert put.headers["Content-Type"] == "video/mp4" and len(put.content) == result["size_bytes"]
    assert result["size_bytes"] <= 8 * 1024 * 1024
    clip = tmp_path / "uploaded.mp4"
    clip.write_bytes(put.content)
    cap = cv2.VideoCapture(str(clip))
    assert abs(cap.get(cv2.CAP_PROP_FRAME_COUNT) - 20 * FPS) <= 2
    cap.release()


@pytest.mark.skipif(find_ffmpeg() is None, reason="ffmpeg is not installed")
def test_clip_is_h264_when_ffmpeg_is_available(
    recorder: SegmentRecorder, clock: FakeClock, tmp_path: Path
) -> None:
    cloud = Cloud(clock)
    fill(recorder, clock, 38)
    status, result = make_service(cloud, clock, recorder)(payload())
    assert status == "done", result
    data = cloud.uploads[0].content
    assert data[4:8] == b"ftyp" and b"avc1" in data[:4096] + data[-4096:] + data
    raw = tmp_path / "raw.mp4"
    assert not encode_h264(raw, tmp_path / "x.mp4", find_ffmpeg() or "ffmpeg")  # missing input


def test_clip_with_blur_reports_faces_blurred(recorder: SegmentRecorder, clock: FakeClock) -> None:
    cloud = Cloud(clock)
    fill(recorder, clock, 38)
    settings = ClipSettings(enabled=True, blur_faces=True)
    service = make_service(cloud, clock, recorder, settings, FaceBlurrer(OneFace()), ffmpeg="")
    status, result = service(payload())
    assert status == "done" and result["faces_blurred"] is True
    assert body(cloud.api.calls("POST", "/clips")[0])["faces_blurred"] is True


def test_waits_for_post_roll_before_cutting(recorder: SegmentRecorder, clock: FakeClock) -> None:
    cloud = Cloud(clock)
    fill(recorder, clock, 30)  # only 5 s after the event so far
    service = make_service(cloud, clock, recorder, ffmpeg="")
    status, _ = service(payload())  # FakeClock.sleep advances time; frames stop at +30 s
    assert status == "done"
    assert clock.time() >= T0 + 35.5  # it waited for event + post_sec
    assert any(s >= 0.5 for s in clock.sleeps)


@pytest.mark.parametrize(
    ("setup", "code"),
    [
        ("disabled", "clips_disabled"),
        ("blur_missing", "face_blur_unavailable"),
        ("empty", "no_footage"),
        ("bad_payload", "invalid_payload"),
        ("unknown_camera", "unknown_camera"),
    ],
)
def test_failures_are_reported_without_uploading(
    recorder: SegmentRecorder, clock: FakeClock, setup: str, code: str
) -> None:
    cloud = Cloud(clock)
    settings = ClipSettings(enabled=True, blur_faces=False)
    data = payload()
    if setup != "empty":
        fill(recorder, clock, 38)
    else:
        clock.advance(40)
    if setup == "disabled":
        settings = ClipSettings(enabled=False)
    elif setup == "blur_missing":
        settings = ClipSettings(enabled=True, blur_faces=True)
    elif setup == "bad_payload":
        data = {"camera_id": 1}
    elif setup == "unknown_camera":
        data["camera_id"] = 5
    status, result = make_service(cloud, clock, recorder, settings, ffmpeg="")(data)
    assert (status, result["error"]) == ("failed", code)
    assert cloud.api.calls("POST", "/clips") == [] and cloud.uploads == []


def test_clips_disabled_by_the_server_and_upload_errors(
    recorder: SegmentRecorder, clock: FakeClock
) -> None:
    fill(recorder, clock, 38)
    cloud = Cloud(clock)
    cloud.api.on("POST", "/clips", lambda r: error(403, "forbidden", {"reason": "clips_disabled"}))
    status, result = make_service(cloud, clock, recorder, ffmpeg="")(payload())
    assert (status, result["error"]) == ("failed", "clips_disabled")

    cloud = Cloud(clock)
    cloud.api.on("PUT", "*", lambda r: httpx.Response(403))
    status, result = make_service(cloud, clock, recorder, ffmpeg="")(payload())
    assert status == "failed" and result["error"] == "upload_failed"
    assert cloud.api.calls("POST", "/clips/77/complete") == []


# --- snapshots ------------------------------------------------------------------------------------
def test_snapshot_is_1280_wide_and_below_500kb() -> None:
    rng = np.random.default_rng(1)
    big = rng.integers(0, 255, (1080, 1920, 3), dtype=np.uint8)  # worst case: pure noise
    jpeg = encode_jpeg(big)
    assert len(jpeg) <= MAX_BYTES
    assert decode(jpeg).shape[1] <= 1280
    assert decode(encode_jpeg(noisy(), quality=80)).shape[:2] == (240, 320)


def test_snapshot_faces_are_blurred_before_upload(clock: FakeClock) -> None:
    cloud = Cloud(clock)
    cloud.api.on("POST", "/snapshots", lambda r: ok({"upload_url": "http://minio.test/s.jpg",
                                                     "headers": {}}))  # fmt: skip
    cloud.api.on("POST", "/snapshots/complete", lambda r: ok({"camera_id": 1}))
    image = noisy(1)
    size = upload_snapshot(cloud.client(), 1, image, FaceBlurrer(OneFace()))
    sent = decode(cloud.uploads[0].content)
    assert size == len(cloud.uploads[0].content)
    inner = (FACE[0] + 8, FACE[1] + 8, FACE[2] - 16, FACE[3] - 16)
    assert region(sent, inner).std() < region(image, inner).std() / 3


# --- real YuNet (slow) ----------------------------------------------------------------------------
@pytest.mark.slow
def test_yunet_blurs_a_real_face() -> None:
    model = CACHE / "face-yunet-2023mar.onnx"
    photo = CACHE / "lena.jpg"
    if not model.is_file() or not photo.is_file():
        pytest.skip("run edge/tools/fetch_face_assets.sh to download YuNet and a test photo")
    from hallvision_edge.detect import sha256_file

    assert sha256_file(model) == YUNET_SPEC.sha256
    image = cv2.imread(str(photo))
    assert image is not None
    boxes = YuNetFaceDetector(model).detect(image)
    assert boxes, "YuNet found no face"
    x, y, w, h = boxes[0]
    out = FaceBlurrer(YuNetFaceDetector(model))(image)
    face = (x, y, w, h)
    assert np.abs(region(out, face).astype(int) - region(image, face).astype(int)).mean() > 2
    assert np.array_equal(out[: max(0, y - h)], image[: max(0, y - h)])
