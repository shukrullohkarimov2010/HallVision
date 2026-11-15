"""Device metrics for the heartbeat (psutil)."""

from __future__ import annotations

from dataclasses import dataclass
from pathlib import Path

import psutil


@dataclass(frozen=True)
class DeviceMetrics:
    cpu_pct: float | None
    mem_pct: float | None
    temp_c: float | None
    disk_free_gb: float | None


def read_temperature() -> float | None:
    sensors = getattr(psutil, "sensors_temperatures", None)
    if sensors is None:
        return None
    try:
        readings = [r.current for group in sensors().values() for r in group if r.current]
    except Exception:  # not supported on this platform / permission problems
        return None
    return round(max(readings), 1) if readings else None


def collect(data_dir: Path) -> DeviceMetrics:
    try:
        cpu: float | None = float(psutil.cpu_percent(interval=None))
        mem: float | None = float(psutil.virtual_memory().percent)
    except Exception:
        cpu = mem = None
    try:
        probe = data_dir if data_dir.exists() else data_dir.parent
        disk: float | None = round(psutil.disk_usage(str(probe)).free / 1e9, 2)
    except Exception:
        disk = None
    return DeviceMetrics(cpu, mem, read_temperature(), disk)
