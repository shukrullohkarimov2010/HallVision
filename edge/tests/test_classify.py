from __future__ import annotations

import cv2
import numpy as np
import pytest

from hallvision_edge.classify import (
    StaffClassifier,
    tableware_detections,
    tableware_in_roi,
    torso_crop,
    uniform_ratio,
)
from hallvision_edge.config import StaffDetection, UniformHsv
from hallvision_edge.detect import PERSON, Detection
from synth import blank

BOX = (0.25, 0.10, 0.45, 0.90)  # person box (normalized)
UNIFORM = UniformHsv(h=(100, 130), s=(80, 255), v=(40, 255))


def hsv_to_bgr(h: int, s: int, v: int) -> tuple[int, int, int]:
    px = cv2.cvtColor(np.array([[[h, s, v]]], np.uint8), cv2.COLOR_HSV2BGR)[0, 0]
    return (int(px[0]), int(px[1]), int(px[2]))


def person_image(shirt_bgr: tuple[int, int, int], w: int = 400, h: int = 300) -> np.ndarray:
    """A person whose torso (15%..55% of the box height) wears `shirt_bgr`, grey elsewhere."""
    img = blank(w, h, (90, 90, 90))
    x1, y1, x2, y2 = BOX
    bh = (y2 - y1) * h
    top, bottom = int(y1 * h + 0.10 * bh), int(y1 * h + 0.60 * bh)
    cv2.rectangle(img, (int(x1 * w), top), (int(x2 * w), bottom), shirt_bgr, -1)
    return img


BLUE_SHIRT = hsv_to_bgr(115, 200, 180)
RED_SHIRT = hsv_to_bgr(0, 200, 180)


def test_torso_crop_geometry() -> None:
    img = np.zeros((100, 200, 3), np.uint8)
    crop = torso_crop(img, (0.0, 0.0, 0.5, 1.0))  # box 100 x 100 px
    assert crop.shape[:2] == (40, 60)  # rows 15..55, columns 20..80
    assert torso_crop(img, (0.9, 0.9, 1.2, 1.3)).shape[0] >= 0  # clipped, no crash


def test_uniform_ratio_on_synthetic_crops() -> None:
    assert uniform_ratio(torso_crop(person_image(BLUE_SHIRT), BOX), UNIFORM) > 0.95
    assert uniform_ratio(torso_crop(person_image(RED_SHIRT), BOX), UNIFORM) == 0.0
    assert uniform_ratio(np.zeros((0, 0, 3), np.uint8), UNIFORM) == 0.0


def test_hue_range_wrapping_around_red() -> None:
    red_uniform = UniformHsv(h=(170, 10), s=(80, 255), v=(40, 255))
    assert uniform_ratio(torso_crop(person_image(RED_SHIRT), BOX), red_uniform) > 0.95
    assert uniform_ratio(torso_crop(person_image(BLUE_SHIRT), BOX), red_uniform) == 0.0


@pytest.mark.parametrize("mode", ["uniform", "both"])
def test_staff_detected_in_uniform_modes(mode: str) -> None:
    clf = StaffClassifier(StaffDetection(mode=mode, uniform_hsv=UNIFORM, min_ratio=0.25))  # type: ignore[arg-type]
    assert clf.is_staff(person_image(BLUE_SHIRT), 1, BOX)
    assert not clf.is_staff(person_image(RED_SHIRT), 2, BOX)


def test_app_mode_never_marks_staff() -> None:
    clf = StaffClassifier(StaffDetection(mode="app", uniform_hsv=UNIFORM))
    assert not clf.is_staff(person_image(BLUE_SHIRT), 1, BOX)


def test_min_ratio_threshold() -> None:
    img = person_image(RED_SHIRT)
    x1, y1, x2, y2 = BOX
    h, w = img.shape[:2]
    # paint 30% of the torso crop width blue: the crop spans 60% of the box width
    crop_x1 = int(x1 * w + 0.2 * (x2 - x1) * w)
    stripe = int(0.3 * 0.6 * (x2 - x1) * w)
    cv2.rectangle(img, (crop_x1, 0), (crop_x1 + stripe, h), BLUE_SHIRT, -1)
    assert StaffClassifier(StaffDetection(uniform_hsv=UNIFORM, min_ratio=0.25)).frame_vote(img, BOX)
    assert not StaffClassifier(StaffDetection(uniform_hsv=UNIFORM, min_ratio=0.4)).frame_vote(
        img, BOX
    )


def test_track_vote_needs_sixty_percent_of_last_ten_frames() -> None:
    clf = StaffClassifier(StaffDetection(mode="both", uniform_hsv=UNIFORM))
    staff, guest = person_image(BLUE_SHIRT), person_image(RED_SHIRT)
    results = [clf.is_staff(guest, 7, BOX) for _ in range(5)]
    results += [clf.is_staff(staff, 7, BOX) for _ in range(5)]
    assert not any(results[:9])  # 5 guest votes keep the majority below 60%
    assert not results[9]  # 5/10 = 50%
    assert clf.is_staff(staff, 7, BOX)  # 6/10 = 60%
    # a single occlusion frame does not flip a confirmed staff member
    for _ in range(4):
        clf.is_staff(staff, 7, BOX)
    assert clf.is_staff(guest, 7, BOX)


def test_vote_history_forgotten_for_lost_tracks_and_on_settings_change() -> None:
    clf = StaffClassifier(StaffDetection(uniform_hsv=UNIFORM))
    clf.is_staff(person_image(BLUE_SHIRT), 3, BOX)
    for _ in range(31):
        clf.end_frame([])
    assert clf._votes == {}
    clf.is_staff(person_image(BLUE_SHIRT), 4, BOX)
    clf.update_settings(StaffDetection(mode="app"))
    assert clf._votes == {}
    assert not clf.is_staff(person_image(BLUE_SHIRT), 4, BOX)


def test_tableware_detection_and_roi() -> None:
    dets = [
        Detection(41, 0.5, (0.15, 0.50, 0.17, 0.52)),  # cup in the table ROI
        Detection(45, 0.2, (0.20, 0.50, 0.22, 0.52)),  # bowl below 0.30 confidence
        Detection(53, 0.6, (0.60, 0.50, 0.62, 0.52)),  # pizza on another table
        Detection(PERSON, 0.9, (0.10, 0.40, 0.20, 0.70)),
        Detection(2, 0.9, (0.10, 0.40, 0.20, 0.70)),  # car: not tableware
    ]
    items = tableware_detections(dets)
    assert sorted(d.cls for d in items) == [41, 53]
    roi = [(0.1, 0.4), (0.3, 0.4), (0.3, 0.7), (0.1, 0.7)]
    assert tableware_in_roi(items, roi)
    assert not tableware_in_roi(items[1:], roi)
    assert tableware_in_roi([d for d in items if d.cls == 53], [(0.5, 0.4), (0.7, 0.4), (0.7, 0.7)])
