"""Runtime settings (env vars prefixed HV_ and optional /etc/hallvision/edge.yaml)."""

from __future__ import annotations

import os
from pathlib import Path
from typing import Any

import yaml
from pydantic import Field
from pydantic_settings import BaseSettings, SettingsConfigDict

DEFAULT_YAML = Path("/etc/hallvision/edge.yaml")


def _load_yaml(path: Path) -> dict[str, Any]:
    if not path.is_file():
        return {}
    data = yaml.safe_load(path.read_text(encoding="utf-8")) or {}
    return {str(k).lower(): v for k, v in data.items()} if isinstance(data, dict) else {}


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_prefix="HV_", extra="ignore")

    api_url: str = "http://127.0.0.1:8080"
    data_dir: Path = Path("/var/lib/hallvision")
    log_level: str = "INFO"
    onnx_providers: str = "CPUExecutionProvider"
    max_process_fps_total: int = Field(default=24, ge=1)
    ring_seconds: int = Field(default=90, ge=10)

    @property
    def providers(self) -> list[str]:
        return [p.strip() for p in self.onnx_providers.split(",") if p.strip()]


def load_settings(yaml_path: Path = DEFAULT_YAML) -> Settings:
    """YAML provides defaults; environment variables override them."""
    overrides = {
        k: v for k, v in _load_yaml(yaml_path).items() if f"HV_{k.upper()}" not in os.environ
    }
    return Settings(**overrides)
