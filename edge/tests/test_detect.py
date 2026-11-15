from __future__ import annotations

import hashlib
import math
import os
from pathlib import Path

import cv2
import numpy as np
import pytest

from hallvision_edge.config import DetectorSpec
from hallvision_edge.detect import (
    PERSON,
    Detection,
    FakeDetector,
    ModelStore,
    ModelUnavailable,
    load_detector,
)
from hallvision_edge.detect.yolox import (
    multiclass_nms,
    postprocess,
    preprocess,
    select_providers,
)
from synth import BLUE, GREEN, blank, draw_box

EDGE_DIR = Path(__file__).resolve().parents[1]
MODEL_CACHE = EDGE_DIR / ".cache-models"
TEST_IMAGE_URL = "https://raw.githubusercontent.com/pjreddie/darknet/master/data/person.jpg"


# --- FakeDetector -------------------------------------------------------------------------------
def test_fake_detector_color_markers_on_synthetic_image() -> None:
    img = blank(640, 480)
    draw_box(img, (0.10, 0.20, 0.25, 0.70), GREEN)
    draw_box(img, (0.60, 0.30, 0.75, 0.80), GREEN)
    draw_box(img, (0.40, 0.50, 0.45, 0.55), BLUE)
    dets = FakeDetector.color_markers().detect(img)
    persons = [d for d in dets if d.cls == PERSON]
    cups = [d for d in dets if d.cls == 41]
    assert len(persons) == 2 and len(cups) == 1
    x1, y1, x2, y2 = persons[0].xyxy
    assert x1 == pytest.approx(0.10, abs=0.01) and y2 == pytest.approx(0.70, abs=0.01)
    assert cups[0].center == pytest.approx((0.425, 0.525), abs=0.01)


def test_fake_detector_sequence_and_constant() -> None:
    a = Detection(PERSON, 0.9, (0.1, 0.1, 0.2, 0.3))
    seq = FakeDetector.from_sequence([[a], [], [a, a]])
    img = blank()
    assert [len(seq.detect(img)) for _ in range(4)] == [1, 0, 2, 0]
    assert seq.calls == 4
    looped = FakeDetector.from_sequence([[a], []], loop=True)
    assert [len(looped.detect(img)) for _ in range(4)] == [1, 0, 1, 0]
    assert FakeDetector.constant([a]).detect(img) == [a]


# --- YOLOX pre/post-processing (no model needed) ------------------------------------------------
def test_preprocess_letterbox() -> None:
    img = np.full((480, 1280, 3), 200, np.uint8)
    blob, ratio = preprocess(img, (640, 640))
    assert blob.shape == (1, 3, 640, 640) and blob.dtype == np.float32
    assert ratio == pytest.approx(0.5)
    assert blob[0, :, 0, 0].tolist() == [200.0, 200.0, 200.0]  # image area, BGR kept
    assert blob[0, :, 639, 0].tolist() == [114.0, 114.0, 114.0]  # padding below the image


def _raw_output() -> np.ndarray:
    out = np.zeros((1, 8400, 85), np.float32)
    idx = 20 * 80 + 10  # stride 8 grid cell (x=10, y=20)
    out[0, idx, :4] = [0.5, 0.5, math.log(4), math.log(8)]  # cx=84, cy=164, w=32, h=64
    out[0, idx, 4] = 0.9  # objectness
    out[0, idx, 5 + PERSON] = 0.9
    dup = idx + 1  # neighbour cell, almost the same box -> suppressed by NMS
    out[0, dup, :4] = [-0.4, 0.5, math.log(4), math.log(8)]
    out[0, dup, 4] = 0.8
    out[0, dup, 5 + PERSON] = 0.8
    return out


def test_postprocess_decodes_boxes_and_applies_nms() -> None:
    dets = postprocess(_raw_output(), 0.5, (480, 1280), (640, 640), conf=0.35, nms_thr=0.5)
    assert len(dets) == 1
    d = dets[0]
    assert d.cls == PERSON and d.conf == pytest.approx(0.81, abs=1e-3)
    # input-space box (68, 132, 100, 196) / ratio 0.5 -> (136, 264, 200, 392) on a 1280x480 frame
    assert d.xyxy == pytest.approx((136 / 1280, 264 / 480, 200 / 1280, 392 / 480), abs=1e-4)


def test_postprocess_conf_threshold() -> None:
    dets = postprocess(_raw_output(), 0.5, (480, 1280), (640, 640), conf=0.85, nms_thr=0.5)
    assert dets == []


def test_nms_is_class_aware() -> None:
    boxes = np.array([[10, 10, 50, 50], [11, 11, 51, 51]], np.float32)
    scores = np.zeros((2, 80), np.float32)
    scores[0, PERSON] = 0.9
    scores[1, 41] = 0.8  # a cup on the same spot is a different class: kept
    kept = multiclass_nms(boxes, scores, nms_thr=0.5, score_thr=0.3)
    assert sorted(c for c, _, _ in kept) == [PERSON, 41]


def test_select_providers() -> None:
    available = ["CPUExecutionProvider", "CUDAExecutionProvider"]
    requested = ["TensorrtExecutionProvider", "CUDAExecutionProvider"]
    assert select_providers(requested, available) == [
        "CUDAExecutionProvider",
        "CPUExecutionProvider",
    ]
    assert select_providers([], available) == ["CPUExecutionProvider"]


# --- model cache --------------------------------------------------------------------------------
def _spec(content: bytes, url: str | None = "https://models.example/yolox.onnx") -> DetectorSpec:
    return DetectorSpec(url=url, sha256=hashlib.sha256(content).hexdigest())


def test_model_store_downloads_verifies_and_caches(tmp_path: Path) -> None:
    calls: list[str] = []

    def downloader(url: str, dest: Path) -> None:
        calls.append(url)
        dest.write_bytes(b"model-v1")

    store = ModelStore(tmp_path / "models", downloader)
    spec = _spec(b"model-v1")
    path = store.ensure(spec)
    assert path.read_bytes() == b"model-v1" and path.name == "yolox-s-1.0.0.onnx"
    assert store.ensure(spec) == path
    assert len(calls) == 1  # cached
    path.write_bytes(b"corrupted")  # checksum mismatch -> downloaded again
    assert store.ensure(spec).read_bytes() == b"model-v1"
    assert len(calls) == 2


def test_model_store_rejects_wrong_checksum(tmp_path: Path) -> None:
    def evil(_url: str, dest: Path) -> None:
        dest.write_bytes(b"evil")

    store = ModelStore(tmp_path, evil)
    with pytest.raises(ModelUnavailable):
        store.ensure(_spec(b"good"))
    assert list(tmp_path.iterdir()) == []


def test_model_store_download_failure_and_missing_local_model(tmp_path: Path) -> None:
    def broken(_url: str, _dest: Path) -> None:
        raise OSError("network down")

    store = ModelStore(tmp_path, broken)
    with pytest.raises(ModelUnavailable):
        store.ensure(_spec(b"x"))
    with pytest.raises(ModelUnavailable):
        store.ensure(DetectorSpec(url=None, sha256=None))
    (tmp_path / "yolox-s.onnx").write_bytes(b"local")  # dev: model placed by hand
    assert store.ensure(DetectorSpec(url=None, sha256=None)).name == "yolox-s.onnx"


def test_load_detector_degraded_when_model_missing(tmp_path: Path) -> None:
    detector, reason = load_detector(
        DetectorSpec(url=None), ModelStore(tmp_path), ["CPUExecutionProvider"]
    )
    assert detector is None and reason is not None and "not found" in reason


# --- real model (pytest -m slow; needs tools/fetch_model.sh .cache-models) ----------------------
@pytest.mark.slow
def test_real_yolox_finds_a_person() -> None:
    model = Path(os.environ.get("HV_TEST_MODEL", MODEL_CACHE / "yolox-s-1.0.0.onnx"))
    if not model.is_file():
        pytest.skip("run tools/fetch_model.sh .cache-models first")
    image_path = MODEL_CACHE / "person.jpg"
    if not image_path.is_file():
        try:
            import httpx

            image_path.write_bytes(httpx.get(TEST_IMAGE_URL, follow_redirects=True).content)
        except Exception as exc:
            pytest.skip(f"test image unavailable: {exc}")
    sha = "c5c2d13e59ae883e6af3b45daea64af4833a4951c92d116ec270d9ddbe998063"
    store = ModelStore(model.parent)
    spec = DetectorSpec(url=None, sha256=sha)
    detector, reason = load_detector(spec, store, ["CPUExecutionProvider"])
    assert detector is not None, reason
    image = cv2.imread(str(image_path))
    assert image is not None
    persons = [d for d in detector.detect(image) if d.cls == PERSON]
    assert len(persons) >= 1
    assert all(0.0 <= v <= 1.0 for d in persons for v in d.xyxy)
