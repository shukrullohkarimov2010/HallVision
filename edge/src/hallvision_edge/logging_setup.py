"""structlog configuration. Never log RTSP credentials or tokens (see redact())."""

from __future__ import annotations

import logging
import re
import sys
from pathlib import Path
from typing import IO, Any

import structlog
from structlog.typing import EventDict

_RTSP_CREDS = re.compile(r"(rtsps?://)[^/@\s]+@")


def redact(value: str) -> str:
    """Mask credentials in RTSP URLs: rtsp://user:pass@host -> rtsp://***@host."""
    return _RTSP_CREDS.sub(r"\1***@", value)


def _redact_processor(_: Any, __: str, event_dict: EventDict) -> EventDict:
    for key, val in event_dict.items():
        if isinstance(val, str):
            event_dict[key] = redact(val)
    return event_dict


class _Tee:
    """Writes every log line to the current stdout (docker/journald) and to a file
    (`hv-edge logs`). stdout is looked up on each write so that redirection keeps working."""

    def __init__(self, file: IO[str]) -> None:
        self._file = file

    def write(self, text: str) -> int:
        sys.stdout.write(text)
        self._file.write(text)
        return len(text)

    def flush(self) -> None:
        sys.stdout.flush()
        self._file.flush()


def _open_log_file(path: Path, max_bytes: int = 20 * 1024 * 1024) -> IO[str]:
    path.parent.mkdir(parents=True, exist_ok=True)
    if path.is_file() and path.stat().st_size > max_bytes:
        path.replace(path.with_suffix(".log.1"))  # one generation is enough for a device
    return path.open("a", encoding="utf-8", buffering=1)


def configure_logging(level: str = "INFO", log_file: Path | None = None) -> None:
    out: Any = None  # None: PrintLogger writes to the current sys.stdout
    if log_file is not None:
        try:
            out = _Tee(_open_log_file(log_file))
        except OSError:
            out = None  # read-only disk: keep logging to stdout
    logging.basicConfig(stream=sys.stdout, level=level.upper(), format="%(message)s")
    structlog.configure(
        processors=[
            structlog.contextvars.merge_contextvars,
            structlog.processors.add_log_level,
            structlog.processors.TimeStamper(fmt="iso", utc=True),
            _redact_processor,
            structlog.processors.JSONRenderer(),
        ],
        wrapper_class=structlog.make_filtering_bound_logger(logging.getLevelName(level.upper())),
        logger_factory=structlog.PrintLoggerFactory(file=out),
        cache_logger_on_first_use=True,
    )
