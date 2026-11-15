"""Face blurring (docs/04-cv-edge.md section 9): YuNet face detector (MIT, OpenCV
`FaceDetectorYN`), Gaussian blur with kernel 31 over the face box enlarged by 20 %."""

from __future__ import annotations

import threading
from abc import ABC, abstractmethod
from pathlib import Path

import cv2
import numpy as np
import structlog

from ..config import DetectorSpec
from ..detect.model_store import Downloader, ModelStore, ModelUnavailable, http_download

log = structlog.get_logger(__name__)

# YuNet from opencv_zoo (MIT); the sha256 pins the exact file.
YUNET_SPEC = DetectorSpec(
    name="face-yunet",
    version="2023mar",
    url="https://github.com/opencv/opencv_zoo/raw/main/models/face_detection_yunet/"
    "face_detection_yunet_2023mar.onnx",
    sha256="8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4",
)

KERNEL = 31
EXPAND = 0.20

FaceBox = tuple[int, int, int, int]  # x, y, w, h in pixels


class FaceBlurUnavailable(RuntimeError):
    """Blurring is required but no face detector could be loaded: nothing may be uploaded."""


class FaceDetector(ABC):
    @abstractmethod
    def detect(self, image: np.ndarray) -> list[FaceBox]: ...


class YuNetFaceDetector(FaceDetector):
    def __init__(self, model_path: Path, score_threshold: float = 0.6) -> None:
        self._net = cv2.FaceDetectorYN.create(
            str(model_path), "", (320, 320), score_threshold, 0.3, 5000
        )
        self._lock = threading.Lock()  # the OpenCV object keeps per-call state

    def detect(self, image: np.ndarray) -> list[FaceBox]:
        h, w = image.shape[:2]
        with self._lock:
            self._net.setInputSize((w, h))
            _, faces = self._net.detect(image)
        if faces is None:
            return []
        return [(int(f[0]), int(f[1]), int(f[2]), int(f[3])) for f in faces]


class FaceBlurrer:
    def __init__(
        self, detector: FaceDetector, kernel: int = KERNEL, expand: float = EXPAND
    ) -> None:
        self.detector = detector
        self.kernel = kernel if kernel % 2 == 1 else kernel + 1
        self.expand = expand

    def __call__(self, image: np.ndarray) -> np.ndarray:
        """A copy of `image` with every detected face blurred."""
        out = image.copy()
        ih, iw = out.shape[:2]
        for x, y, w, h in self.detector.detect(image):
            dx, dy = w * self.expand / 2.0, h * self.expand / 2.0
            x1, y1 = max(0, int(x - dx)), max(0, int(y - dy))
            x2, y2 = min(iw, int(x + w + dx)), min(ih, int(y + h + dy))
            if x2 <= x1 or y2 <= y1:
                continue
            region = out[y1:y2, x1:x2]
            out[y1:y2, x1:x2] = cv2.GaussianBlur(region, (self.kernel, self.kernel), 0)
        return out


def load_face_blurrer(
    models_dir: Path, downloader: Downloader = http_download
) -> FaceBlurrer | None:
    """YuNet from the model cache (downloaded and verified on first use); None if unavailable."""
    try:
        path = ModelStore(models_dir, downloader).ensure(YUNET_SPEC)
        return FaceBlurrer(YuNetFaceDetector(path))
    except (ModelUnavailable, cv2.error, OSError) as exc:
        log.error("face_detector_unavailable", error=str(exc))
        return None
