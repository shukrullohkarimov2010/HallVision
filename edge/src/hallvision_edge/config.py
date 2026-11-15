"""Device configuration delivered by `GET /api/edge/v1/config` (docs/03-api.md section 10,
contract docs/contracts/edge-config.schema.json). Camera URLs carry credentials: they are excluded
from repr() and must only be logged through `CameraConfig.safe_url`."""

from __future__ import annotations

from typing import Any, Literal

from pydantic import BaseModel, ConfigDict, Field

from .logging_setup import redact

Point = tuple[float, float]


class _Model(BaseModel):
    model_config = ConfigDict(extra="ignore", frozen=True)


class UniformHsv(_Model):
    h: tuple[int, int] = (100, 130)
    s: tuple[int, int] = (80, 255)
    v: tuple[int, int] = (40, 255)


class StaffDetection(_Model):
    mode: Literal["uniform", "app", "both"] = "both"
    uniform_hsv: UniformHsv = Field(default_factory=UniformHsv)
    min_ratio: float = 0.25


class ClipSettings(_Model):
    enabled: bool = False
    pre_sec: int = 10
    post_sec: int = 10
    blur_faces: bool = True


class VenueSettings(_Model):
    use_tableware: bool = True
    staff_detection: StaffDetection = Field(default_factory=StaffDetection)
    smoothing_sec: int = 3
    obs_heartbeat_sec: int = 10
    clip: ClipSettings = Field(default_factory=ClipSettings)


class DetectorSpec(_Model):
    name: str = "yolox-s"
    version: str = "1.0.0"
    url: str | None = None
    sha256: str | None = None
    input: tuple[int, int] = (640, 640)
    conf: float = 0.35
    nms: float = 0.5


class ModelSpec(_Model):
    detector: DetectorSpec = Field(default_factory=DetectorSpec)


class Venue(_Model):
    id: int
    timezone: str = "UTC"


class RoiConfig(_Model):
    table_id: int
    polygon: list[Point]


class AreaGeometry(_Model):
    p1: Point | None = None
    p2: Point | None = None
    in_side: Literal["left", "right"] | None = None
    polygon: list[Point] | None = None


class AreaConfig(_Model):
    id: int
    type: Literal["entrance_line", "queue_area", "ignore_area"]
    geometry: AreaGeometry


class CameraConfig(_Model):
    id: int
    name: str
    source_type: Literal["rtsp", "file"]
    url: str | None = Field(default=None, repr=False)
    file_path: str | None = None
    fps_target: int = 3
    rois: list[RoiConfig] = Field(default_factory=list)
    areas: list[AreaConfig] = Field(default_factory=list)

    @property
    def safe_url(self) -> str:
        """Source description without credentials (safe for logs)."""
        if self.source_type == "file":
            return f"file:{self.file_path}"
        return redact(self.url or "")

    def source_key(self) -> tuple[str, str | None, str | None]:
        """Identity of the video source: a change means the capture must be reopened."""
        return (self.source_type, self.url, self.file_path)


class EdgeConfig(_Model):
    config_version: int
    venue: Venue
    settings: VenueSettings = Field(default_factory=VenueSettings)
    model: ModelSpec = Field(default_factory=ModelSpec)
    cameras: list[CameraConfig] = Field(default_factory=list)

    def camera(self, camera_id: int) -> CameraConfig | None:
        return next((c for c in self.cameras if c.id == camera_id), None)

    @classmethod
    def from_response(cls, body: dict[str, Any]) -> EdgeConfig:
        """Parse the `{"data": {...}}` envelope of GET /config."""
        return cls.model_validate(body.get("data", body))
