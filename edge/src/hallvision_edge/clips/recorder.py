"""`capture_clip` command (docs/04-cv-edge.md section 9): cut the interval out of the segment
ring, blur faces frame by frame, encode H.264 (ffmpeg) and upload via a pre-signed URL."""

from __future__ import annotations

import shutil
import subprocess
import tempfile
from collections.abc import Callable
from pathlib import Path
from typing import Any

import cv2
import structlog

from ..api_client import ApiClient, ApiError
from ..clock import Clock, parse_iso
from ..config import ClipSettings
from .blur import FaceBlurrer, FaceBlurUnavailable
from .ring_buffer import FPS, SegmentRecorder

log = structlog.get_logger(__name__)

MAX_CLIP_BYTES = 8 * 1024 * 1024
MAX_WINDOW_SEC = 60.0
SAFETY_MARGIN_SEC = 0.5
MAX_WAIT_SEC = 90.0

Outcome = tuple[str, dict[str, Any]]


class ClipError(Exception):
    def __init__(self, code: str, **extra: Any) -> None:
        super().__init__(code)
        self.code = code
        self.extra = extra


def find_ffmpeg() -> str | None:
    return shutil.which("ffmpeg")


def cut_clip(
    recorder: SegmentRecorder,
    t0: float,
    t1: float,
    out_path: Path,
    blurrer: FaceBlurrer | None = None,
) -> int:
    """Write frames of [t0, t1) to `out_path` (mp4v, 5 fps); returns the number of frames."""
    writer: cv2.VideoWriter | None = None
    count = 0
    try:
        for seg in recorder.segments():
            if seg.end <= t0 or seg.start >= t1:
                continue
            for ts, image in seg.read():
                if ts < t0 or ts >= t1:
                    continue
                if blurrer is not None:
                    image = blurrer(image)
                if writer is None:
                    h, w = image.shape[:2]
                    writer = cv2.VideoWriter(
                        str(out_path), cv2.VideoWriter.fourcc(*"mp4v"), FPS, (w, h)
                    )
                    if not writer.isOpened():
                        raise ClipError("encode_failed")
                writer.write(image)
                count += 1
    finally:
        if writer is not None:
            writer.release()
    return count


def encode_h264(src: Path, dst: Path, ffmpeg: str, crf: int = 28) -> bool:
    """`ffmpeg -preset veryfast -crf 28`; False if ffmpeg failed (caller keeps the mp4v file)."""
    cmd = [
        ffmpeg, "-y", "-loglevel", "error", "-i", str(src),
        "-vf", "scale=trunc(iw/2)*2:trunc(ih/2)*2",
        "-c:v", "libx264", "-preset", "veryfast", "-crf", str(crf),
        "-pix_fmt", "yuv420p", "-movflags", "+faststart", "-an", str(dst),
    ]  # fmt: skip
    try:
        done = subprocess.run(cmd, capture_output=True, timeout=120, check=False)
    except (OSError, subprocess.SubprocessError):
        return False
    return done.returncode == 0 and dst.is_file() and dst.stat().st_size > 0


class ClipService:
    """Handler of `capture_clip`; register it with `CommandExecutor.register`."""

    def __init__(
        self,
        api: ApiClient,
        clock: Clock,
        recorder_for: Callable[[int], SegmentRecorder | None],
        clip_settings: Callable[[], ClipSettings],
        blurrer_for: Callable[[], FaceBlurrer | None],
        work_dir: Path | None = None,
        ffmpeg: str | None = None,
    ) -> None:
        self.api = api
        self.clock = clock
        self._recorder_for = recorder_for
        self._settings = clip_settings
        self._blurrer_for = blurrer_for
        self._work_dir = work_dir
        self.ffmpeg = ffmpeg if ffmpeg is not None else find_ffmpeg()

    def __call__(self, payload: dict[str, Any]) -> Outcome:
        try:
            return "done", self._capture(payload)
        except ClipError as exc:
            return "failed", {"error": exc.code, **exc.extra}
        except FaceBlurUnavailable:
            return "failed", {"error": "face_blur_unavailable"}
        except ApiError as exc:
            reason = exc.details.get("reason")
            return "failed", {"error": reason or exc.code, "status": exc.status}

    def _capture(self, payload: dict[str, Any]) -> dict[str, Any]:
        settings = self._settings()
        if not settings.enabled:
            raise ClipError("clips_disabled")
        try:
            camera_id = int(payload["camera_id"])
            event_uuid = str(payload["event_uuid"])
            occurred = parse_iso(str(payload["occurred_at"]))
        except (KeyError, ValueError, TypeError) as exc:
            raise ClipError("invalid_payload") from exc
        pre = min(float(payload.get("pre_sec", settings.pre_sec)), MAX_WINDOW_SEC)
        post = min(float(payload.get("post_sec", settings.post_sec)), MAX_WINDOW_SEC)
        recorder = self._recorder_for(camera_id)
        if recorder is None:
            raise ClipError("unknown_camera")
        blurrer = self._blurrer_for() if settings.blur_faces else None
        if settings.blur_faces and blurrer is None:
            raise FaceBlurUnavailable()  # never upload an unblurred clip when blur is required

        self._wait_for(occurred + post, recorder)
        t0, t1 = occurred - pre, occurred + post
        with tempfile.TemporaryDirectory(dir=self._work_dir, prefix="clip-") as tmp:
            raw, final = Path(tmp) / "raw.mp4", Path(tmp) / "clip.mp4"
            frames = cut_clip(recorder, t0, t1, raw, blurrer)
            if frames == 0:
                raise ClipError("no_footage")
            path = self._encode(raw, final)
            size = path.stat().st_size
            if size > MAX_CLIP_BYTES:
                raise ClipError("clip_too_large", size_bytes=size)
            duration = round(frames / FPS)
            clip = self.api.create_clip(
                {
                    "camera_id": camera_id,
                    "event_uuid": event_uuid,
                    "duration_sec": duration,
                    "faces_blurred": blurrer is not None,
                    "size_bytes": size,
                }
            )
            url = clip.get("upload_url")
            clip_id = clip.get("clip_id")
            if not isinstance(url, str) or not isinstance(clip_id, int):
                raise ClipError("invalid_response")
            headers = {str(k): str(v) for k, v in (clip.get("headers") or {}).items()}
            if not any(k.lower() == "content-type" for k in headers):
                headers["Content-Type"] = "video/mp4"
            self.api.upload(url, path.read_bytes(), headers)
            self.api.complete_clip(clip_id)
        return {
            "clip_id": clip_id,
            "duration_sec": duration,
            "size_bytes": size,
            "faces_blurred": blurrer is not None,
        }

    def _wait_for(self, until: float, recorder: SegmentRecorder) -> None:
        """Wait until the ring holds material up to `until`, then close the running segment."""
        deadline = self.clock.monotonic() + MAX_WAIT_SEC
        while self.clock.time() < until + SAFETY_MARGIN_SEC:
            if self.clock.monotonic() > deadline:
                raise ClipError("timeout")
            self.clock.sleep(0.5)
        recorder.rotate()

    def _encode(self, raw: Path, final: Path) -> Path:
        if not self.ffmpeg:
            log.warning("ffmpeg_missing", hint="clip stays mp4v and may not play in browsers")
            return raw
        for crf in (28, 34):
            if encode_h264(raw, final, self.ffmpeg, crf):
                if final.stat().st_size <= MAX_CLIP_BYTES:
                    return final
            else:
                log.warning("ffmpeg_failed", crf=crf)
                return raw
        return final
