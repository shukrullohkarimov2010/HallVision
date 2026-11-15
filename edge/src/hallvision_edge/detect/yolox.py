"""YOLOX-s (COCO, Apache-2.0) ONNX detector. Pre/post-processing follows the official YOLOX
reference (`yolox/data/data_augment.py::preproc`, `yolox/utils/demo_utils.py::demo_postprocess`,
`multiclass_nms_class_aware`)."""

from __future__ import annotations

from collections.abc import Sequence
from pathlib import Path
from typing import Any

import cv2
import numpy as np

from .base import Detection, Detector

STRIDES = (8, 16, 32)


def preprocess(image: np.ndarray, input_size: tuple[int, int]) -> tuple[np.ndarray, float]:
    """Letterbox to `input_size` (h, w): resize keeping aspect, pad bottom/right with 114.
    YOLOX expects BGR with values 0..255 as float32, layout NCHW."""
    ih, iw = input_size
    padded = np.full((ih, iw, 3), 114, dtype=np.uint8)
    ratio = min(ih / image.shape[0], iw / image.shape[1])
    nh, nw = int(image.shape[0] * ratio), int(image.shape[1] * ratio)
    resized = cv2.resize(image, (nw, nh), interpolation=cv2.INTER_LINEAR).astype(np.uint8)
    padded[:nh, :nw] = resized
    blob = np.ascontiguousarray(padded.transpose(2, 0, 1)[None], dtype=np.float32)
    return blob, ratio


def demo_postprocess(outputs: np.ndarray, input_size: tuple[int, int]) -> np.ndarray:
    """Decode grid-relative outputs (N, A, 5 + C) into absolute cx, cy, w, h (input pixels)."""
    grids = []
    expanded = []
    for stride in STRIDES:
        hsize, wsize = input_size[0] // stride, input_size[1] // stride
        xv, yv = np.meshgrid(np.arange(wsize), np.arange(hsize))
        grid = np.stack((xv, yv), 2).reshape(1, -1, 2)
        grids.append(grid)
        expanded.append(np.full((*grid.shape[:2], 1), stride))
    grid_all = np.concatenate(grids, 1)
    strides_all = np.concatenate(expanded, 1)
    out = outputs.astype(np.float32, copy=True)
    out[..., :2] = (out[..., :2] + grid_all) * strides_all
    out[..., 2:4] = np.exp(out[..., 2:4]) * strides_all
    return out


def nms(boxes: np.ndarray, scores: np.ndarray, threshold: float) -> list[int]:
    """Greedy IoU non-maximum suppression (single class); returns kept indices."""
    x1, y1, x2, y2 = boxes[:, 0], boxes[:, 1], boxes[:, 2], boxes[:, 3]
    areas = (x2 - x1 + 1) * (y2 - y1 + 1)
    order = scores.argsort()[::-1]
    keep: list[int] = []
    while order.size > 0:
        i = int(order[0])
        keep.append(i)
        xx1 = np.maximum(x1[i], x1[order[1:]])
        yy1 = np.maximum(y1[i], y1[order[1:]])
        xx2 = np.minimum(x2[i], x2[order[1:]])
        yy2 = np.minimum(y2[i], y2[order[1:]])
        inter = np.maximum(0.0, xx2 - xx1 + 1) * np.maximum(0.0, yy2 - yy1 + 1)
        iou = inter / (areas[i] + areas[order[1:]] - inter)
        order = order[np.where(iou <= threshold)[0] + 1]
    return keep


def multiclass_nms(
    boxes: np.ndarray, scores: np.ndarray, nms_thr: float, score_thr: float
) -> list[tuple[int, float, np.ndarray]]:
    """Class-aware NMS: [(cls, score, box_xyxy)]."""
    result: list[tuple[int, float, np.ndarray]] = []
    for cls_id in range(scores.shape[1]):
        cls_scores = scores[:, cls_id]
        mask = cls_scores > score_thr
        if not mask.any():
            continue
        valid_boxes, valid_scores = boxes[mask], cls_scores[mask]
        for k in nms(valid_boxes, valid_scores, nms_thr):
            result.append((cls_id, float(valid_scores[k]), valid_boxes[k]))
    return result


def postprocess(
    output: np.ndarray,
    ratio: float,
    image_shape: tuple[int, int],
    input_size: tuple[int, int],
    conf: float,
    nms_thr: float,
) -> list[Detection]:
    """Raw model output (1, A, 85) -> detections normalized to the original image."""
    predictions = demo_postprocess(output, input_size)[0]
    boxes = predictions[:, :4]
    scores = predictions[:, 4:5] * predictions[:, 5:]
    xyxy = np.empty_like(boxes)
    xyxy[:, 0] = boxes[:, 0] - boxes[:, 2] / 2.0
    xyxy[:, 1] = boxes[:, 1] - boxes[:, 3] / 2.0
    xyxy[:, 2] = boxes[:, 0] + boxes[:, 2] / 2.0
    xyxy[:, 3] = boxes[:, 1] + boxes[:, 3] / 2.0
    xyxy /= ratio
    h, w = image_shape
    detections = []
    for cls_id, score, box in multiclass_nms(xyxy, scores, nms_thr, conf):
        x1 = float(np.clip(box[0] / w, 0.0, 1.0))
        y1 = float(np.clip(box[1] / h, 0.0, 1.0))
        x2 = float(np.clip(box[2] / w, 0.0, 1.0))
        y2 = float(np.clip(box[3] / h, 0.0, 1.0))
        if x2 > x1 and y2 > y1:
            detections.append(Detection(cls_id, round(score, 4), (x1, y1, x2, y2)))
    return detections


def select_providers(requested: Sequence[str], available: Sequence[str]) -> list[str]:
    """Requested ONNX Runtime providers that are installed, CPU always last as a fallback."""
    chosen = [p for p in requested if p in available and p != "CPUExecutionProvider"]
    return [*chosen, "CPUExecutionProvider"]


class OnnxYoloxDetector(Detector):
    def __init__(
        self,
        model_path: Path,
        providers: Sequence[str] = ("CPUExecutionProvider",),
        input_size: tuple[int, int] = (640, 640),
        conf: float = 0.35,
        nms_thr: float = 0.5,
        name: str = "yolox-s",
        version: str = "1.0.0",
    ) -> None:
        import onnxruntime as ort

        self.providers = select_providers(providers, ort.get_available_providers())
        self._session: Any = ort.InferenceSession(str(model_path), providers=self.providers)
        self._input = self._session.get_inputs()[0].name
        self.input_size = input_size
        self.conf = conf
        self.nms_thr = nms_thr
        self.name = name
        self.version = version

    def detect(self, image: np.ndarray) -> list[Detection]:
        blob, ratio = preprocess(image, self.input_size)
        output = self._session.run(None, {self._input: blob})[0]
        return postprocess(
            np.asarray(output),
            ratio,
            (int(image.shape[0]), int(image.shape[1])),
            self.input_size,
            self.conf,
            self.nms_thr,
        )
