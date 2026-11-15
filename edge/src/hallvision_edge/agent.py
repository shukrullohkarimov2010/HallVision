"""Agent: owns the cameras, the inference/sender threads and applies configuration hot
(docs/04-cv-edge.md section 3). The SyncWorker (sync.py) drives config polling, heartbeat and
commands against it."""

from __future__ import annotations

import threading
from collections.abc import Callable
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass
from functools import partial
from pathlib import Path
from typing import Any

import structlog

from . import __version__, metrics
from .adaptive import AdaptiveFps
from .api_client import ApiClient, DeviceRejected
from .capture import CaptureWorker, FrameRing, FrameSource, make_source
from .clips import (
    ClipService,
    FaceBlurrer,
    FaceBlurUnavailable,
    SegmentRecorder,
    load_face_blurrer,
)
from .clock import Clock, SystemClock, iso_utc
from .commands import CommandExecutor
from .config import CameraConfig, ClipSettings, DetectorSpec, EdgeConfig
from .detect import Detector, ModelStore, load_detector
from .outbox import Outbox
from .pipeline import CameraProcessor, InferenceWorker, flow_key
from .sender import OutboxSender
from .settings import Settings
from .state import StateStore

log = structlog.get_logger(__name__)

SourceFactory = Callable[[CameraConfig], FrameSource]
DetectorLoader = Callable[[DetectorSpec], tuple[Detector | None, str | None]]
BlurrerLoader = Callable[[Path], FaceBlurrer | None]


@dataclass
class CameraRuntime:
    config: CameraConfig
    capture: CaptureWorker
    processor: CameraProcessor
    ring: FrameRing
    recorder: SegmentRecorder


class Agent:
    def __init__(
        self,
        settings: Settings,
        api: ApiClient,
        clock: Clock | None = None,
        source_factory: SourceFactory | None = None,
        detector_loader: DetectorLoader | None = None,
        outbox: Outbox | None = None,
        threaded: bool = True,
        blurrer_loader: BlurrerLoader | None = None,
    ) -> None:
        self.settings = settings
        self.api = api
        self.clock = clock or SystemClock()
        self.threaded = threaded
        self.state = StateStore(settings.data_dir)
        self.outbox = outbox or Outbox(settings.data_dir / "outbox.db", clock=self.clock)
        self._source_factory = source_factory or (lambda cam: make_source(cam, self.clock))
        self._detector_loader = detector_loader or self._default_loader
        self._blurrer_loader = blurrer_loader or load_face_blurrer
        self._blurrer: FaceBlurrer | None = None
        self.started_at = self.clock.time()
        self.config: EdgeConfig | None = None
        self.etag: str | None = None
        self.detector: Detector | None = None
        self.degraded_reason: str | None = None
        self.cameras: dict[int, CameraRuntime] = {}
        self.fatal: DeviceRejected | None = None
        self.stop_event = threading.Event()
        self._lock = threading.RLock()
        self._pool: ThreadPoolExecutor | None = (
            ThreadPoolExecutor(max_workers=4, thread_name_prefix="command") if threaded else None
        )
        self.adaptive = AdaptiveFps(self._apply_fps, settings.max_process_fps_total, self.clock)
        self.inference = InferenceWorker(
            None, self.outbox, clock=self.clock, on_latency=self.adaptive.observe
        )
        self.sender = OutboxSender(self.outbox, api, clock=self.clock, on_fatal=self.on_fatal)
        self.commands = CommandExecutor(self)
        self.clips = ClipService(
            api,
            self.clock,
            recorder_for=self._recorder_for,
            clip_settings=self._clip_settings,
            blurrer_for=self.face_blurrer,
        )
        self.commands.register("capture_clip", self.clips)

    # --- lifecycle -------------------------------------------------------------------------------
    def start(self) -> None:
        """Start from the cached config (works offline); threads only when `threaded`."""
        cached, etag = self.state.load_config() if self.config is None else (None, None)
        if cached is not None:
            self.apply_config(cached, etag)
        if self.threaded:
            self.inference.start()
            self.sender.start()

    def stop(self, flush_timeout_sec: float = 5.0) -> None:
        """SIGTERM: stop capture, write partial flow, give the sender a last chance."""
        self.stop_event.set()
        with self._lock:
            runtimes = list(self.cameras.values())
        for rt in runtimes:
            rt.capture.stop()
        self.inference.stop()
        self.inference.flush_flow()
        if self.fatal is None:
            self.sender.flush(flush_timeout_sec)
        self.sender.stop()
        if self._pool is not None:
            self._pool.shutdown(wait=False, cancel_futures=True)
        for rt in runtimes:
            if rt.capture.is_alive():
                rt.capture.join(timeout=2.0)
        self.outbox.close()
        self.api.close()

    def on_fatal(self, exc: DeviceRejected) -> None:
        """401 / 403 device_not_activated: stop with a clear message (data stays in the outbox)."""
        self.fatal = exc
        log.error("agent_stopped", reason=exc.human_reason)
        self.stop_event.set()

    def run_async(self, fn: Callable[[], None]) -> None:
        """Long commands (snapshot, clip) run beside the sync loop."""
        if self._pool is not None:
            self._pool.submit(fn)
        else:
            fn()

    # --- detector --------------------------------------------------------------------------------
    def _default_loader(self, spec: DetectorSpec) -> tuple[Detector | None, str | None]:
        store = ModelStore(self.settings.data_dir / "models")
        return load_detector(spec, store, self.settings.providers)

    def _set_detector(self, spec: DetectorSpec) -> None:
        detector, reason = self._detector_loader(spec)
        self.detector = detector
        self.degraded_reason = reason
        self.inference.detector = detector
        if detector is None:
            log.error("agent_degraded", reason=reason)

    def retry_detector(self) -> bool:
        """Degraded mode: try again to obtain the model. True if the detector is ready now."""
        if self.detector is not None or self.config is None:
            return self.detector is not None
        self._set_detector(self.config.model.detector)
        return self.detector is not None

    # --- configuration ---------------------------------------------------------------------------
    def apply_config(self, config: EdgeConfig, etag: str | None = None) -> None:
        """Hot reload: unchanged cameras keep running, changed ones are reconfigured/reopened."""
        with self._lock:
            old = self.config
            self.config = config
            self.etag = etag
            if old is None or old.model.detector != config.model.detector:
                self._set_detector(config.model.detector)
            wanted = {c.id: c for c in config.cameras}
            for cam_id in [i for i in self.cameras if i not in wanted]:
                self._remove_camera(cam_id)
            for cam_id, cam in wanted.items():
                rt = self.cameras.get(cam_id)
                if rt is None:
                    self._add_camera(cam)
                elif rt.config.source_key() != cam.source_key():
                    self._remove_camera(cam_id)
                    self._add_camera(cam)
                else:
                    self._update_camera(rt, cam)
            self.inference.set_cameras([(rt.capture, rt.processor) for rt in self.cameras.values()])
            self.adaptive.set_cameras({i: rt.config.fps_target for i, rt in self.cameras.items()})
        log.info("config_applied", config_version=config.config_version, cameras=len(wanted))

    def _add_camera(self, cam: CameraConfig) -> None:
        ring = FrameRing()
        assert self.config is not None
        recorder = SegmentRecorder(
            cam.id,
            Path(self.settings.data_dir) / "ring" / str(cam.id),
            self.clock,
            retention_sec=self.settings.ring_seconds,
            enabled=self.config.settings.clip.enabled,
        )
        capture = CaptureWorker(
            cam.id,
            partial(self._source_factory, cam),
            cam.fps_target,
            sinks=[ring, recorder],
            clock=self.clock,
        )
        processor = CameraProcessor(cam, self.config.settings)
        self.cameras[cam.id] = CameraRuntime(cam, capture, processor, ring, recorder)
        if self.threaded and not self.stop_event.is_set():
            capture.start()

    def _remove_camera(self, cam_id: int) -> None:
        rt = self.cameras.pop(cam_id, None)
        if rt is None:
            return
        rt.capture.stop()
        rt.recorder.close(delete=True)
        # keep the partial flow bucket of the removed camera
        for bucket in rt.processor.flush():
            self.outbox.put("flow", bucket, uuid=flow_key(bucket))

    def _update_camera(self, rt: CameraRuntime, cam: CameraConfig) -> None:
        assert self.config is not None
        if cam.fps_target != rt.config.fps_target:
            rt.capture.set_fps_target(cam.fps_target)
            rt.processor.set_fps(cam.fps_target)
        rt.processor.reconfigure(cam, self.config.settings, rt.processor.conf_person)
        rt.recorder.set_enabled(self.config.settings.clip.enabled)
        rt.config = cam

    def sync_config(self, force: bool = False) -> bool:
        """`GET /config` with ETag. True if a new configuration was applied."""
        response = self.api.get_config(None if force else self.etag)
        if response.not_modified or response.body is None:
            return False
        config = EdgeConfig.from_response(response.body)
        if (
            not force
            and self.config is not None
            and config.config_version == (self.config.config_version)
        ):
            self.etag = response.etag
            return False
        self.state.save_config(response.body, response.etag)
        self.apply_config(config, response.etag)
        return True

    def _apply_fps(self, camera_id: int, fps: int) -> None:
        rt = self.cameras.get(camera_id)
        if rt is not None:
            rt.capture.set_fps(fps)
            rt.processor.set_fps(fps)

    def adapt_fps(self) -> bool:
        return self.adaptive.evaluate()

    def open_source(self, camera: CameraConfig) -> FrameSource:
        """A new, unopened source for `camera` (used by test_camera and calibration)."""
        return self._source_factory(camera)

    def face_blurrer(self) -> FaceBlurrer | None:
        """YuNet-based blurrer (loaded on first use); None when it cannot be obtained."""
        if self._blurrer is None:
            self._blurrer = self._blurrer_loader(Path(self.settings.data_dir) / "models")
        return self._blurrer

    def blurrer_for_snapshots(self) -> FaceBlurrer | None:
        """Blur snapshots when the venue asks for it; never upload an unblurred one if it must be
        blurred."""
        if self.config is None or not self.config.settings.clip.blur_faces:
            return None
        blurrer = self.face_blurrer()
        if blurrer is None:
            raise FaceBlurUnavailable("face detector is not available")
        return blurrer

    def _recorder_for(self, camera_id: int) -> SegmentRecorder | None:
        rt = self.cameras.get(camera_id)
        return rt.recorder if rt is not None else None

    def _clip_settings(self) -> ClipSettings:
        return self.config.settings.clip if self.config is not None else ClipSettings()

    # --- heartbeat -------------------------------------------------------------------------------
    def heartbeat_body(self) -> dict[str, Any]:
        m = metrics.collect(Path(self.settings.data_dir))
        cameras = []
        with self._lock:
            runtimes = list(self.cameras.values())
        for rt in runtimes:
            st = rt.capture.stats()
            status = "degraded" if st.status == "online" and self.detector is None else st.status
            cameras.append(
                {
                    "id": st.id,
                    "status": status,
                    "fps": st.fps,
                    "last_frame_at": iso_utc(st.last_frame_at) if st.last_frame_at else None,
                    "latency_ms": st.latency_ms,
                }
            )
        detector = self.detector
        return {
            "agent_version": __version__,
            "model_version": detector.version if detector is not None else None,
            "uptime_sec": max(0, int(self.clock.time() - self.started_at)),
            "cpu_pct": m.cpu_pct,
            "mem_pct": m.mem_pct,
            "gpu_pct": None,
            "temp_c": m.temp_c,
            "disk_free_gb": m.disk_free_gb,
            "outbox_size": self.outbox.size(),
            "clock_skew_ms": self.api.clock_skew_ms,
            "cameras": cameras,
        }
