"""Model download/cache with sha256 verification (`DATA_DIR/models`, docs/04-cv-edge.md section 5).
A model that cannot be obtained puts the agent into `degraded` mode (reported in heartbeat)."""

from __future__ import annotations

import hashlib
import os
from collections.abc import Callable, Sequence
from pathlib import Path

import httpx
import structlog

from ..config import DetectorSpec
from .base import Detector

log = structlog.get_logger(__name__)

Downloader = Callable[[str, Path], None]


class ModelUnavailable(RuntimeError):
    pass


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 20), b""):
            digest.update(chunk)
    return digest.hexdigest()


def http_download(url: str, dest: Path) -> None:
    with httpx.stream("GET", url, follow_redirects=True, timeout=60.0) as resp:
        resp.raise_for_status()
        with dest.open("wb") as fh:
            for chunk in resp.iter_bytes(1 << 20):
                fh.write(chunk)


class ModelStore:
    def __init__(self, models_dir: Path, downloader: Downloader = http_download) -> None:
        self.dir = models_dir
        self._download = downloader

    def path_for(self, spec: DetectorSpec) -> Path:
        return self.dir / f"{spec.name}-{spec.version}.onnx"

    def ensure(self, spec: DetectorSpec) -> Path:
        """Cached model if its sha256 matches, otherwise (re)download. Raises ModelUnavailable."""
        self.dir.mkdir(parents=True, exist_ok=True)
        target = self.path_for(spec)
        if target.is_file() and self._valid(target, spec.sha256):
            return target
        if target.is_file():
            log.warning("model_checksum_mismatch", model=target.name)
            target.unlink()
        if not spec.url:
            # Dev: no URL in the config, the model is placed on the device by hand.
            fallback = self.dir / f"{spec.name}.onnx"
            if fallback.is_file() and self._valid(fallback, spec.sha256):
                return fallback
            raise ModelUnavailable(f"model {spec.name} {spec.version} not found in {self.dir}")
        tmp = target.with_suffix(".part")
        try:
            self._download(spec.url, tmp)
        except Exception as exc:
            tmp.unlink(missing_ok=True)
            raise ModelUnavailable(f"download of {spec.name} failed: {exc}") from exc
        if not self._valid(tmp, spec.sha256):
            tmp.unlink(missing_ok=True)
            raise ModelUnavailable(f"sha256 mismatch for {spec.name} {spec.version}")
        os.replace(tmp, target)
        log.info("model_downloaded", model=target.name)
        return target

    @staticmethod
    def _valid(path: Path, sha256: str | None) -> bool:
        return sha256 is None or sha256_file(path) == sha256.lower()


def load_detector(
    spec: DetectorSpec, store: ModelStore, providers: Sequence[str]
) -> tuple[Detector | None, str | None]:
    """(detector, None) or (None, reason) when the agent must run `degraded`."""
    try:
        path = store.ensure(spec)
        from .yolox import OnnxYoloxDetector

        detector = OnnxYoloxDetector(
            path,
            providers=providers,
            input_size=(spec.input[0], spec.input[1]),
            conf=spec.conf,
            nms_thr=spec.nms,
            name=spec.name,
            version=spec.version,
        )
    except Exception as exc:  # missing model, broken file, ONNX runtime error
        log.error("detector_unavailable", error=str(exc))
        return None, str(exc)
    return detector, None
