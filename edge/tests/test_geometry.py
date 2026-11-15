from __future__ import annotations

import pytest

from hallvision_edge.config import AreaConfig, AreaGeometry, CameraConfig, RoiConfig
from hallvision_edge.detect import PERSON, Detection
from hallvision_edge.mapping import (
    Roi,
    anchor_point,
    area_polygons,
    assign_roi,
    box_center,
    build_rois,
    in_any_polygon,
    point_in_polygon,
    polygon_area,
    polygon_centroid,
    scale_polygon,
    side_sign,
)
from hallvision_edge.track import PersonTracker

SQUARE = [(0.1, 0.4), (0.3, 0.4), (0.3, 0.7), (0.1, 0.7)]
L_SHAPE = [(0.0, 0.0), (0.4, 0.0), (0.4, 0.1), (0.1, 0.1), (0.1, 0.4), (0.0, 0.4)]


@pytest.mark.parametrize(
    ("point", "inside"),
    [
        ((0.2, 0.5), True),
        ((0.05, 0.5), False),
        ((0.35, 0.5), False),
        ((0.2, 0.39), False),
        ((0.1, 0.5), True),  # on the edge
        ((0.3, 0.7), True),  # on a vertex
    ],
)
def test_point_in_square(point: tuple[float, float], inside: bool) -> None:
    assert point_in_polygon(point, SQUARE) is inside


def test_point_in_concave_polygon() -> None:
    assert point_in_polygon((0.05, 0.3), L_SHAPE)
    assert point_in_polygon((0.3, 0.05), L_SHAPE)
    assert not point_in_polygon((0.3, 0.3), L_SHAPE)  # the notch of the L
    assert not point_in_polygon((0.5, 0.5), [(0.0, 0.0), (1.0, 1.0)])  # degenerate


def test_area_and_centroid() -> None:
    assert polygon_area(SQUARE) == pytest.approx(0.06)
    assert polygon_centroid(SQUARE) == pytest.approx((0.2, 0.55))
    assert polygon_area(list(reversed(SQUARE))) == pytest.approx(0.06)  # orientation-free
    assert polygon_centroid([(0.0, 0.0), (0.5, 0.5), (1.0, 1.0)]) == pytest.approx((0.5, 0.5))


def test_scale_polygon_from_centroid() -> None:
    scaled = scale_polygon(SQUARE, 1.08)
    assert polygon_centroid(scaled) == pytest.approx((0.2, 0.55))
    assert polygon_area(scaled) == pytest.approx(0.06 * 1.08**2)
    assert scaled[0] == pytest.approx((0.2 - 0.1 * 1.08, 0.55 - 0.15 * 1.08))


def test_anchor_point_is_lower_torso() -> None:
    assert anchor_point((0.2, 0.2, 0.4, 0.6)) == pytest.approx((0.3, 0.5))
    assert box_center((0.2, 0.2, 0.4, 0.6)) == pytest.approx((0.3, 0.4))


def test_roi_margin_includes_points_just_outside() -> None:
    roi = Roi.create(12, SQUARE)
    assert roi.contains((0.095, 0.55))  # 0.005 outside the drawn edge, inside the margin
    assert not roi.contains((0.08, 0.55))


def test_assign_roi_simple_and_none() -> None:
    rois = [Roi.create(1, SQUARE), Roi.create(2, [(0.5, 0.4), (0.7, 0.4), (0.7, 0.7), (0.5, 0.7)])]
    assert assign_roi((0.2, 0.5), rois) == 1
    assert assign_roi((0.6, 0.5), rois) == 2
    assert assign_roi((0.4, 0.5), rois) is None
    assert assign_roi((0.2, 0.5), []) is None


def test_assign_roi_overlap_picks_nearest_centroid() -> None:
    left = Roi.create(1, [(0.1, 0.1), (0.5, 0.1), (0.5, 0.5), (0.1, 0.5)])
    right = Roi.create(2, [(0.4, 0.1), (0.8, 0.1), (0.8, 0.5), (0.4, 0.5)])
    assert assign_roi((0.42, 0.3), [left, right]) == 1  # closer to the left centroid (0.3)
    assert assign_roi((0.48, 0.3), [left, right]) == 2  # closer to the right centroid (0.6)


def test_assign_roi_tie_picks_smaller_area() -> None:
    big = Roi.create(1, [(0.0, 0.0), (0.6, 0.0), (0.6, 0.6), (0.0, 0.6)])  # centroid (0.3, 0.3)
    small = Roi.create(2, [(0.2, 0.2), (0.4, 0.2), (0.4, 0.4), (0.2, 0.4)])  # same centroid
    assert assign_roi((0.3, 0.3), [big, small]) == 2
    assert assign_roi((0.3, 0.3), [small, big]) == 2


def test_line_side_sign() -> None:
    p1, p2 = (0.0, 0.5), (1.0, 0.5)  # horizontal line drawn left to right
    assert side_sign(p1, p2, (0.5, 0.4)) == -1  # above on screen = left of the direction
    assert side_sign(p1, p2, (0.5, 0.6)) == 1
    assert side_sign(p1, p2, (0.5, 0.5)) == 0


def test_build_rois_and_areas_from_camera_config() -> None:
    cam = CameraConfig(
        id=11,
        name="Hall",
        source_type="file",
        file_path="/x.mp4",
        rois=[RoiConfig(table_id=12, polygon=SQUARE)],
        areas=[
            AreaConfig(id=1, type="ignore_area", geometry=AreaGeometry(polygon=SQUARE)),
            AreaConfig(
                id=2,
                type="entrance_line",
                geometry=AreaGeometry(p1=(0.1, 0.9), p2=(0.4, 0.9), in_side="left"),
            ),
        ],
    )
    rois = build_rois(cam)
    assert [r.table_id for r in rois] == [12]
    ignore = area_polygons(cam.areas, "ignore_area")
    assert len(ignore) == 1
    assert in_any_polygon((0.2, 0.5), ignore) and not in_any_polygon((0.9, 0.9), ignore)


def test_tracker_keeps_ids_for_moving_people() -> None:
    tracker = PersonTracker(fps=3)
    ids: list[list[int]] = []
    for i in range(6):
        persons = [
            Detection(PERSON, 0.9, (0.10 + i * 0.01, 0.1, 0.20 + i * 0.01, 0.4)),
            Detection(PERSON, 0.8, (0.50, 0.5, 0.60, 0.8)),
        ]
        tracks = tracker.update(persons)
        ids.append(sorted(t.tracker_id for t in tracks))
        assert all(t.anchor == anchor_point(t.xyxy) for t in tracks)
    assert all(row == ids[0] for row in ids) and len(set(ids[0])) == 2


def test_tracker_handles_empty_frames_and_fps_change() -> None:
    tracker = PersonTracker(fps=3)
    assert tracker.update([]) == []
    person = Detection(PERSON, 0.9, (0.1, 0.1, 0.2, 0.4))
    # ByteTrack confirms a new track only on its second frame (except on the very first frame)
    assert tracker.update([person]) == []
    tracks = tracker.update([person])
    assert len(tracks) == 1 and tracks[0].conf == pytest.approx(0.9)
    tracker.set_fps(2)
    assert tracker.fps == 2
