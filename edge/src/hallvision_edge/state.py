"""Persistent device state in DATA_DIR: device.json (token, chmod 600) and the config cache."""

from __future__ import annotations

import json
import os
import tempfile
from dataclasses import asdict, dataclass
from pathlib import Path
from typing import Any

from .config import EdgeConfig


@dataclass(frozen=True)
class DeviceState:
    device_id: int
    device_token: str
    poll_interval_sec: int = 5
    heartbeat_interval_sec: int = 30

    def __repr__(self) -> str:  # never print the token
        return f"DeviceState(device_id={self.device_id}, device_token=***)"


def _write_private(path: Path, data: dict[str, Any]) -> None:
    """Atomic write readable only by the owner (0600)."""
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp = tempfile.mkstemp(dir=path.parent, prefix=f".{path.name}.")
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump(data, fh)
        os.chmod(tmp, 0o600)
        os.replace(tmp, path)
    except BaseException:
        Path(tmp).unlink(missing_ok=True)
        raise
    os.chmod(path, 0o600)


class StateStore:
    def __init__(self, data_dir: Path) -> None:
        self.data_dir = data_dir
        self.device_file = data_dir / "device.json"
        self.config_file = data_dir / "config.json"

    def load_device(self) -> DeviceState | None:
        if not self.device_file.is_file():
            return None
        raw = json.loads(self.device_file.read_text(encoding="utf-8"))
        return DeviceState(
            device_id=int(raw["device_id"]),
            device_token=str(raw["device_token"]),
            poll_interval_sec=int(raw.get("poll_interval_sec", 5)),
            heartbeat_interval_sec=int(raw.get("heartbeat_interval_sec", 30)),
        )

    def save_device(self, state: DeviceState) -> None:
        _write_private(self.device_file, asdict(state))

    def load_config(self) -> tuple[EdgeConfig | None, str | None]:
        """Last applied config (lets the agent start offline) and its ETag."""
        if not self.config_file.is_file():
            return None, None
        try:
            raw = json.loads(self.config_file.read_text(encoding="utf-8"))
            return EdgeConfig.from_response(raw["body"]), raw.get("etag")
        except (ValueError, KeyError, TypeError):
            return None, None

    def save_config(self, body: dict[str, Any], etag: str | None) -> None:
        # Contains camera URLs with credentials: same 0600 protection as the token.
        _write_private(self.config_file, {"etag": etag, "body": body})
