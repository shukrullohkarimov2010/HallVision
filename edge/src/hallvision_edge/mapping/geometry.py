"""Plane geometry in normalized frame coordinates (0..1, y grows downwards)."""

from __future__ import annotations

from collections.abc import Sequence

Point = tuple[float, float]
Box = tuple[float, float, float, float]

ANCHOR_HEIGHT_RATIO = 0.75


def point_in_polygon(point: Point, polygon: Sequence[Point]) -> bool:
    """Ray casting (even-odd rule); points exactly on an edge count as inside."""
    x, y = point
    n = len(polygon)
    if n < 3:
        return False
    inside = False
    j = n - 1
    for i in range(n):
        xi, yi = polygon[i]
        xj, yj = polygon[j]
        if _on_segment(point, (xi, yi), (xj, yj)):
            return True
        if (yi > y) != (yj > y):
            x_cross = (xj - xi) * (y - yi) / (yj - yi) + xi
            if x < x_cross:
                inside = not inside
        j = i
    return inside


def _on_segment(p: Point, a: Point, b: Point, eps: float = 1e-12) -> bool:
    cross = (b[0] - a[0]) * (p[1] - a[1]) - (b[1] - a[1]) * (p[0] - a[0])
    if abs(cross) > eps:
        return False
    return (
        min(a[0], b[0]) - eps <= p[0] <= max(a[0], b[0]) + eps
        and min(a[1], b[1]) - eps <= p[1] <= max(a[1], b[1]) + eps
    )


def polygon_area(polygon: Sequence[Point]) -> float:
    """Absolute area (shoelace formula)."""
    s = 0.0
    n = len(polygon)
    for i in range(n):
        x1, y1 = polygon[i]
        x2, y2 = polygon[(i + 1) % n]
        s += x1 * y2 - x2 * y1
    return abs(s) / 2.0


def polygon_centroid(polygon: Sequence[Point]) -> Point:
    """Area centroid; vertex mean for degenerate (zero-area) polygons."""
    a = 0.0
    cx = 0.0
    cy = 0.0
    n = len(polygon)
    for i in range(n):
        x1, y1 = polygon[i]
        x2, y2 = polygon[(i + 1) % n]
        f = x1 * y2 - x2 * y1
        a += f
        cx += (x1 + x2) * f
        cy += (y1 + y2) * f
    if abs(a) < 1e-12:
        return (sum(p[0] for p in polygon) / n, sum(p[1] for p in polygon) / n)
    a *= 0.5
    return (cx / (6 * a), cy / (6 * a))


def scale_polygon(polygon: Sequence[Point], factor: float) -> list[Point]:
    """Scale around the centroid (the shapely-free ROI margin of `04 §5`: factor 1.08)."""
    cx, cy = polygon_centroid(polygon)
    return [(cx + (x - cx) * factor, cy + (y - cy) * factor) for x, y in polygon]


def box_center(box: Box) -> Point:
    x1, y1, x2, y2 = box
    return ((x1 + x2) / 2.0, (y1 + y2) / 2.0)


def anchor_point(box: Box) -> Point:
    """Lower torso of a person: (cx, y_min + 0.75 * h); stable for seated people."""
    x1, y1, x2, y2 = box
    return ((x1 + x2) / 2.0, y1 + ANCHOR_HEIGHT_RATIO * (y2 - y1))


def line_side(p1: Point, p2: Point, point: Point) -> float:
    """Cross product (p2 - p1) x (point - p1): > 0 on one side, < 0 on the other, 0 on the line."""
    return (p2[0] - p1[0]) * (point[1] - p1[1]) - (p2[1] - p1[1]) * (point[0] - p1[0])


def side_sign(p1: Point, p2: Point, point: Point) -> int:
    v = line_side(p1, p2, point)
    return 1 if v > 0 else -1 if v < 0 else 0


def distance(a: Point, b: Point) -> float:
    return float(((a[0] - b[0]) ** 2 + (a[1] - b[1]) ** 2) ** 0.5)
