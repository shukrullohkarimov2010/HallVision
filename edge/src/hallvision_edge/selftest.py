"""`hv-edge selftest` (docs/04-cv-edge.md section 13): API link, model, every camera, disk space."""

from __future__ import annotations

import time
from collections.abc import Callable
from dataclasses import dataclass
from pathlib import Path

import numpy as np
import structlog

from .api_client import ApiClient, ApiError, DeviceRejected
from .capture import FrameSource
from .clips import find_ffmpeg
from .clock import Clock, SystemClock
from .config import CameraConfig, DetectorSpec, EdgeConfig
from .detect import Detector
from .logging_setup import redact
from .metrics import collect
from .state import StateStore

log = structlog.get_logger(__name__)

CAMERA_SECONDS = 5.0
MIN_DISK_GB = 1.0
SKEW_WARN_MS = 5000

DetectorLoader = Callable[[DetectorSpec], tuple[Detector | None, str | None]]
SourceFactory = Callable[[CameraConfig], FrameSource]


@dataclass(frozen=True)
class Check:
    name: str
    status: str  # ok | warn | fail
    detail: str


def render(checks: list[Check]) -> str:
    width = max((len(c.name) for c in checks), default=4)
    lines = [f"{c.status.upper():<5} {c.name:<{width}}  {c.detail}" for c in checks]
    failed = sum(c.status == "fail" for c in checks)
    warned = sum(c.status == "warn" for c in checks)
    lines.append(
        f"selftest: {len(checks) - failed - warned} ok, {warned} warnings, {failed} failed"
    )
    return "\n".join(lines)


def has_failures(checks: list[Check]) -> bool:
    return any(c.status == "fail" for c in checks)


def load_config(api: ApiClient | None, store: StateStore) -> tuple[EdgeConfig | None, Check]:
    """Fresh config from the API, otherwise the cached one."""
    cached, _ = store.load_config()
    if api is None:
        if cached is None:
            return None, Check("api", "fail", "device is not activated: run `hv-edge activate`")
        return cached, Check("api", "warn", "not activated, using the cached config")
    try:
        response = api.get_config()
    except DeviceRejected as exc:
        return cached, Check("api", "fail", exc.human_reason)
    except ApiError as exc:
        if cached is not None:
            return cached, Check("api", "warn", f"cloud unreachable ({exc.code}); cached config")
        return None, Check("api", "fail", f"cloud unreachable: {exc.code}")
    if response.body is None:
        return cached, Check("api", "fail", "empty config response")
    config = EdgeConfig.from_response(response.body)
    skew = api.clock_skew_ms
    detail = f"config_version={config.config_version}, clock_skew_ms={skew}"
    if skew is not None and abs(skew) > SKEW_WARN_MS:
        return config, Check("api", "warn", f"{detail}: check NTP on this device")
    return config, Check("api", "ok", detail)


def check_disk(data_dir: Path) -> Check:
    free = collect(data_dir).disk_free_gb
    if free is None:
        return Check("disk", "warn", "cannot read free space")
    if free < MIN_DISK_GB:
        return Check("disk", "fail", f"{free} GB free in {data_dir}, need >= {MIN_DISK_GB} GB")
    return Check("disk", "ok", f"{free} GB free in {data_dir}")


def check_model(config: EdgeConfig, loader: DetectorLoader) -> tuple[Detector | None, list[Check]]:
    detector, reason = loader(config.model.detector)
    spec = config.model.detector
    if detector is None:
        return None, [Check("model", "fail", f"{spec.name} {spec.version}: {reason}")]
    blank = np.full((480, 640, 3), 114, dtype=np.uint8)
    detector.detect(blank)  # warm-up
    t0 = time.perf_counter()
    for _ in range(3):
        detector.detect(blank)
    ms = (time.perf_counter() - t0) / 3 * 1000
    budget = sum(c.fps_target for c in config.cameras)
    status, note = "ok", ""
    if budget and ms > 1000.0 / budget * 0.8:
        status, note = "warn", f"; too slow for {budget} fps in total (limit {800 / budget:.0f} ms)"
    return detector, [
        Check("model", status, f"{spec.name} {spec.version}, {ms:.0f} ms/frame{note}")
    ]


def check_camera(cam: CameraConfig, factory: SourceFactory, clock: Clock, seconds: float) -> Check:
    name = f"camera {cam.id} ({cam.name})"
    source = factory(cam)
    try:
        source.open()
        start = clock.monotonic()
        frames = 0
        size: tuple[int, int] | None = None
        while clock.monotonic() - start < seconds:
            image = source.read()
            if image is None:
                clock.sleep(0.1)
                continue
            frames += 1
            size = (int(image.shape[1]), int(image.shape[0]))
        elapsed = max(clock.monotonic() - start, 1e-6)
    except Exception as exc:  # SourceError / OSError: messages carry no credentials
        return Check(name, "fail", redact(str(exc)))
    finally:
        source.close()
    if frames == 0 or size is None:
        return Check(name, "fail", f"no frames in {seconds:.0f} s ({cam.safe_url})")
    fps = frames / elapsed
    detail = f"{size[0]}x{size[1]}, {fps:.1f} fps measured ({cam.safe_url})"
    if size[0] < 1280 or fps < cam.fps_target:
        return Check(name, "warn", detail + "; resolution below 720p or fps below fps_target")
    return Check(name, "ok", detail)


def run_selftest(
    config: EdgeConfig | None,
    api_check: Check,
    data_dir: Path,
    detector_loader: DetectorLoader,
    source_factory: SourceFactory,
    clock: Clock | None = None,
    camera_seconds: float | None = None,
) -> list[Check]:
    clock = clock or SystemClock()
    seconds = CAMERA_SECONDS if camera_seconds is None else camera_seconds
    checks = [api_check, check_disk(data_dir)]
    if config is None:
        return checks
    _, model_checks = check_model(config, detector_loader)
    checks += model_checks
    if not config.cameras:
        checks.append(Check("cameras", "warn", "no cameras in the config yet"))
    for cam in config.cameras:
        checks.append(check_camera(cam, source_factory, clock, seconds))
    if config.settings.clip.enabled and find_ffmpeg() is None:
        checks.append(Check("ffmpeg", "warn", "not installed: clips will not be H.264"))
    return checks
