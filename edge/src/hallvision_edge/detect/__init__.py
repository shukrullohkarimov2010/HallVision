"""Object detection: `Detector` interface, YOLOX ONNX implementation, FakeDetector, model cache."""

from .base import FOOD_CLASSES, PERSON, TABLEWARE_CLASSES, Detection, Detector
from .fake import FakeDetector
from .model_store import ModelStore, ModelUnavailable, load_detector, sha256_file

__all__ = [
    "FOOD_CLASSES",
    "PERSON",
    "TABLEWARE_CLASSES",
    "Detection",
    "Detector",
    "FakeDetector",
    "ModelStore",
    "ModelUnavailable",
    "load_detector",
    "sha256_file",
]
