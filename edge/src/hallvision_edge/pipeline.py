"""Frame processing pipeline (docs/04-cv-edge.md section 4) and the InferenceWorker thread."""

from __future__ import annotations

import threading
from collections.abc import Callable, Sequence
from dataclasses import dataclass, field
from typing import Any, Protocol

import structlog

from .capture.sources import Frame
from .capture.worker import CaptureWorker
from .classify.staff_uniform import StaffClassifier
from .classify.tableware import tableware_detections, tableware_in_roi
from .clock import Clock, SystemClock
from .config import CameraConfig, VenueSettings
from .detect.base import PERSON, Detection, Detector
from .flow import FlowAggregator
from .mapping.geometry import anchor_point
from .mapping.roi import area_polygons, assign_roi, build_rois, in_any_polygon
from .observe.emitter import ObservationEmitter
from .observe.smoothing import RoiSample
from .outbox import Outbox
from .track.bytetrack import PersonTracker, Track

log = structlog.get_logger(__name__)


class FlowSink(Protocol):
    """Receives tracks of every processed frame (FlowAggregator, T34)."""

    def update(self, ts: float, tracks: Sequence[Track]) -> list[dict[str, Any]]: ...

    def tick(self, now: float) -> list[dict[str, Any]]: ...

    def flush(self) -> list[dict[str, Any]]: ...

    def set_fps(self, fps: int) -> None: ...


def default_flow_factory(camera: CameraConfig, fps: int) -> FlowSink:
    return FlowAggregator.from_camera(camera, fps)


@dataclass
class FrameResult:
    observations: list[dict[str, Any]] = field(default_factory=list)
    flow: list[dict[str, Any]] = field(default_factory=list)
    tracks: list[Track] = field(default_factory=list)


class CameraProcessor:
    """Per-camera state: tracker, staff votes, smoothers, flow counters."""

    def __init__(
        self,
        camera: CameraConfig,
        settings: VenueSettings,
        conf_person: float = 0.35,
        flow_factory: Callable[[CameraConfig, int], FlowSink | None] | None = default_flow_factory,
    ) -> None:
        self.camera = camera
        self.settings = settings
        self.conf_person = conf_person
        self._flow_factory = flow_factory
        self.tracker = PersonTracker(camera.fps_target)
        self.staff = StaffClassifier(settings.staff_detection)
        self.rois = build_rois(camera)
        self.ignore = area_polygons(camera.areas, "ignore_area")
        self.emitter = ObservationEmitter(
            camera.id,
            [r.table_id for r in self.rois],
            settings.smoothing_sec,
            settings.obs_heartbeat_sec,
        )
        self.flow = flow_factory(camera, camera.fps_target) if flow_factory else None
        self._pending_flow: list[dict[str, Any]] = []
        self.sample_hook: Callable[[int, RoiSample], None] | None = None  # calibration

    def reconfigure(
        self, camera: CameraConfig, settings: VenueSettings, conf_person: float
    ) -> None:
        """Hot reload: geometry/settings change without losing tracker state."""
        geometry_changed = camera.rois != self.camera.rois or camera.areas != self.camera.areas
        self.camera = camera
        self.settings = settings
        self.conf_person = conf_person
        self.staff.update_settings(settings.staff_detection)
        self.rois = build_rois(camera)
        self.ignore = area_polygons(camera.areas, "ignore_area")
        self.emitter.reconfigure(
            [r.table_id for r in self.rois], settings.smoothing_sec, settings.obs_heartbeat_sec
        )
        if geometry_changed and self._flow_factory is not None:
            if self.flow is not None:
                self._pending_flow.extend(self.flow.flush())
            self.flow = self._flow_factory(camera, self.tracker.fps)

    def set_fps(self, fps: int) -> None:
        self.tracker.set_fps(fps)
        if self.flow is not None:
            self.flow.set_fps(fps)

    def tick(self, now: float) -> list[dict[str, Any]]:
        """No frame arrived: still close finished flow buckets."""
        out, self._pending_flow = self._pending_flow, []
        if self.flow is not None:
            out.extend(self.flow.tick(now))
        return out

    def flush(self) -> list[dict[str, Any]]:
        """Shutdown: the partial flow bucket of the current minute."""
        out, self._pending_flow = self._pending_flow, []
        if self.flow is not None:
            out.extend(self.flow.flush())
        return out

    def process(self, frame: Frame, detections: Sequence[Detection]) -> FrameResult:
        persons = [d for d in detections if d.cls == PERSON and d.conf >= self.conf_person]
        persons = [p for p in persons if not in_any_polygon(anchor_point(p.xyxy), self.ignore)]
        tracks = self.tracker.update(persons)
        for t in tracks:
            t.is_staff = self.staff.is_staff(frame.image, t.tracker_id, t.xyxy)
        self.staff.end_frame([t.tracker_id for t in tracks])
        items = tableware_detections(detections)
        for roi in self.rois:
            in_roi = [t for t in tracks if assign_roi(t.anchor, self.rois) == roi.table_id]
            sample = RoiSample(
                ts=frame.ts,
                people=len(in_roi),
                staff=sum(t.is_staff for t in in_roi),
                tableware=tableware_in_roi(items, roi.polygon),
                conf=sum(t.conf for t in in_roi) / len(in_roi) if in_roi else 1.0,
            )
            self.emitter.add(roi.table_id, sample)
            if self.sample_hook is not None:
                self.sample_hook(roi.table_id, sample)
        flow, self._pending_flow = self._pending_flow, []
        if self.flow is not None:
            flow.extend(self.flow.update(frame.ts, tracks))
        return FrameResult(self.emitter.collect(frame.ts), flow, tracks)


class InferenceWorker(threading.Thread):
    """Single detector for the device: frames are taken round-robin from the camera queues."""

    def __init__(
        self,
        detector: Detector | None,
        outbox: Outbox,
        clock: Clock | None = None,
        on_latency: Callable[[float], None] | None = None,
    ) -> None:
        super().__init__(name="inference", daemon=True)
        self.detector = detector
        self.outbox = outbox
        self._clock = clock or SystemClock()
        self._on_latency = on_latency
        self._stop_event = threading.Event()
        self._lock = threading.Lock()
        self._cameras: list[tuple[CaptureWorker, CameraProcessor]] = []
        self._next = 0
        self.frames_processed = 0

    def stop(self) -> None:
        self._stop_event.set()

    def set_cameras(self, cameras: Sequence[tuple[CaptureWorker, CameraProcessor]]) -> None:
        with self._lock:
            self._cameras = list(cameras)
            self._next = 0

    def run(self) -> None:
        while not self._stop_event.is_set():
            try:
                if not self.step():
                    self.tick_idle()
                    self._clock.wait(self._stop_event, 0.02)
            except Exception as exc:  # one bad frame must not kill inference
                log.error("inference_error", error=str(exc))
                self._clock.wait(self._stop_event, 0.5)

    def step(self) -> bool:
        """Process at most one frame (next camera with a frame). False if nothing was ready."""
        with self._lock:
            cameras = list(self._cameras)
            start = self._next
        n = len(cameras)
        for k in range(n):
            idx = (start + k) % n
            capture, processor = cameras[idx]
            frame = capture.queue.get_nowait()
            if frame is None:
                continue
            with self._lock:
                self._next = (idx + 1) % max(1, len(self._cameras))
            self.process(capture, processor, frame)
            return True
        return False

    def tick_idle(self) -> None:
        """Without new frames flow buckets of a finished minute are still delivered."""
        now = self._clock.time()
        with self._lock:
            cameras = list(self._cameras)
        for _, processor in cameras:
            self._store_flow(processor.tick(now))

    def flush_flow(self) -> None:
        """Shutdown: write the partial buckets of the current minute to the outbox."""
        with self._lock:
            cameras = list(self._cameras)
        for _, processor in cameras:
            self._store_flow(processor.flush())

    def _store_flow(self, buckets: Sequence[dict[str, Any]]) -> None:
        for bucket in buckets:
            self.outbox.put("flow", bucket, uuid=flow_key(bucket))

    def process(self, capture: CaptureWorker, processor: CameraProcessor, frame: Frame) -> None:
        if self.detector is None:
            return  # degraded: no model, nothing to observe
        t0 = self._clock.monotonic()
        detections = self.detector.detect(frame.image)
        result = processor.process(frame, detections)
        elapsed = self._clock.monotonic() - t0
        capture.latency_ms = int(max(0.0, self._clock.time() - frame.ts) * 1000)
        if self._on_latency is not None:
            self._on_latency(elapsed)
        self.frames_processed += 1
        if result.observations:
            self.outbox.put_many("observations", result.observations)
        self._store_flow(result.flow)


def flow_key(bucket: dict[str, Any]) -> str:
    """Deterministic outbox key: one record per (camera_id, area_id, bucket_start)."""
    return f"flow:{bucket['camera_id']}:{bucket.get('area_id')}:{bucket['bucket_start']}"
