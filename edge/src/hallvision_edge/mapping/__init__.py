"""Frame geometry: ROI membership, anchors, lines."""

from .geometry import (
    anchor_point,
    box_center,
    line_side,
    point_in_polygon,
    polygon_area,
    polygon_centroid,
    scale_polygon,
    side_sign,
)
from .roi import ROI_SCALE, Roi, area_polygons, assign_roi, build_rois, in_any_polygon

__all__ = [
    "ROI_SCALE",
    "Roi",
    "anchor_point",
    "area_polygons",
    "assign_roi",
    "box_center",
    "build_rois",
    "in_any_polygon",
    "line_side",
    "point_in_polygon",
    "polygon_area",
    "polygon_centroid",
    "scale_polygon",
    "side_sign",
]
