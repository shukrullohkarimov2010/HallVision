"""structlog configuration. Never log RTSP credentials or tokens (see redact())."""

from __future__ import annotations

import logging
import re
import sys
from typing import Any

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


def configure_logging(level: str = "INFO") -> None:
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
        logger_factory=structlog.PrintLoggerFactory(),
        cache_logger_on_first_use=True,
    )
