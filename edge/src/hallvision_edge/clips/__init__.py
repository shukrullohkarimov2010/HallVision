"""Event clips and face blurring (docs/04-cv-edge.md section 9)."""

from .blur import (
    YUNET_SPEC,
    FaceBlurrer,
    FaceBlurUnavailable,
    FaceDetector,
    YuNetFaceDetector,
    load_face_blurrer,
)
from .recorder import ClipError, ClipService, cut_clip, encode_h264, find_ffmpeg
from .ring_buffer import FPS, Segment, SegmentRecorder

__all__ = [
    "FPS",
    "YUNET_SPEC",
    "ClipError",
    "ClipService",
    "FaceBlurUnavailable",
    "FaceBlurrer",
    "FaceDetector",
    "Segment",
    "SegmentRecorder",
    "YuNetFaceDetector",
    "cut_clip",
    "encode_h264",
    "find_ffmpeg",
    "load_face_blurrer",
]
