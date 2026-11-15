"""`hv-edge calibrate --camera ID --seconds N` (docs/04-cv-edge.md section 13): runs the real
pipeline on a camera (or a recorded video) and reports, per ROI, how often people / tableware /
staff were seen, so that installers and the pilot team can tune ROIs and thresholds."""

from __future__ import annotations

from collections.abc import Callable
from dataclasses import dataclass, field

from .capture import FrameSource
from .capture.sources import Frame
from .clock import Clock, SystemClock
from .config import CameraConfig, VenueSettings
from .detect import Detector
from .mapping.geometry import polygon_area
from .observe.smoothing import RoiSample
from .pipeline import CameraProcessor

SMALL_ROI = 0.01  # share of the frame
LARGE_ROI = 0.35
LOW_CONFIDENCE = 0.5


@dataclass
class RoiStats:
    table_id: int
    area: float
    frames: int = 0
    people_frames: int = 0
    staff_frames: int = 0
    tableware_frames: int = 0
    conf_sum: float = 0.0
    people_max: int = 0

    def add(self, sample: RoiSample) -> None:
        self.frames += 1
        self.people_max = max(self.people_max, sample.people)
        if sample.people > 0:
            self.people_frames += 1
            self.conf_sum += sample.conf
        if sample.staff > 0:
            self.staff_frames += 1
        if sample.tableware:
            self.tableware_frames += 1

    @property
    def avg_conf(self) -> float | None:
        return self.conf_sum / self.people_frames if self.people_frames else None

    def warnings(self, use_tableware: bool = True) -> list[str]:
        out: list[str] = []
        if self.area < SMALL_ROI:
            out.append("ROI is very small (< 1% of the frame)")
        if self.area > LARGE_ROI:
            out.append("ROI is very large (> 35% of the frame)")
        if self.frames == 0:
            out.append("no frames processed")
            return out
        if self.people_frames == 0:
            out.append("no people in the ROI at all: check the polygon, camera angle, light")
        elif self.avg_conf is not None and self.avg_conf < LOW_CONFIDENCE:
            out.append(f"low detection confidence ({self.avg_conf:.2f})")
        if use_tableware and self.tableware_frames == 0:
            out.append("tableware is never detected")
        return out


@dataclass
class CalibrationReport:
    camera_id: int
    frames: int = 0
    seconds: float = 0.0
    avg_inference_ms: float = 0.0
    rois: list[RoiStats] = field(default_factory=list)
    use_tableware: bool = True

    def render(self) -> str:
        head = (
            f"camera {self.camera_id}: {self.frames} frames analysed in {self.seconds:.0f} s, "
            f"inference {self.avg_inference_ms:.0f} ms/frame"
        )
        cols = (
            f"{'table':>6} {'area%':>6} {'people%':>8} {'staff%':>7} {'tableware%':>11} {'conf':>5}"
        )
        lines = [head, cols + "  warnings"]
        for r in self.rois:
            n = max(r.frames, 1)
            conf = f"{r.avg_conf:.2f}" if r.avg_conf is not None else "-"
            warn = "; ".join(r.warnings(self.use_tableware)) or "-"
            lines.append(
                f"{r.table_id:>6} {r.area * 100:>6.1f} {r.people_frames * 100 / n:>8.1f} "
                f"{r.staff_frames * 100 / n:>7.1f} {r.tableware_frames * 100 / n:>11.1f} "
                f"{conf:>5}  {warn}"
            )
        if not self.rois:
            lines.append("no ROIs configured for this camera")
        return "\n".join(lines)


def run_calibration(
    camera: CameraConfig,
    settings: VenueSettings,
    detector: Detector,
    source: FrameSource,
    seconds: float,
    clock: Clock | None = None,
    source_fps: float | None = None,
    on_progress: Callable[[float], None] | None = None,
) -> CalibrationReport:
    """Process `seconds` of video. `source_fps` set -> a recorded file is analysed on its own
    (virtual) timeline as fast as possible; None -> a live camera analysed in real time."""
    clock = clock or SystemClock()
    processor = CameraProcessor(camera, settings, flow_factory=None)
    stats = {r.table_id: RoiStats(r.table_id, polygon_area(r.polygon)) for r in processor.rois}

    def hook(table_id: int, sample: RoiSample) -> None:
        stats[table_id].add(sample)

    processor.sample_hook = hook
    report = CalibrationReport(
        camera.id, rois=list(stats.values()), use_tableware=settings.use_tableware
    )
    step = 1.0 / max(1, camera.fps_target)
    started = clock.time()
    next_due = float("-inf")
    index = 0
    inference_total = 0.0
    source.open()
    try:
        while True:
            image = source.read()
            if image is None:
                break
            ts = started + index / source_fps if source_fps else clock.time()
            index += 1
            if ts - started >= seconds:
                break
            if ts < next_due:
                continue
            next_due = ts + step
            t0 = clock.monotonic()
            detections = detector.detect(image)
            processor.process(Frame(camera.id, ts, image), detections)
            inference_total += clock.monotonic() - t0
            report.frames += 1
            if on_progress is not None:
                on_progress((ts - started) / seconds)
    finally:
        source.close()
    report.seconds = (index / source_fps) if source_fps else clock.time() - started
    if report.frames:
        report.avg_inference_ms = inference_total / report.frames * 1000
    return report
