"""OutboxSender: ships queued observations and flow buckets in batches of <= 200."""

from __future__ import annotations

import threading
from collections.abc import Callable
from dataclasses import dataclass, field
from typing import Any

import structlog

from .api_client import ApiClient, ApiError, DeviceRejected
from .clock import Clock, SystemClock
from .outbox import BATCH_LIMIT, Outbox, OutboxItem

log = structlog.get_logger(__name__)

KINDS = ("observations", "flow")
HOUSEKEEPING_EVERY_SEC = 60.0


@dataclass
class SendReport:
    sent: int = 0
    rejected: int = 0
    retried: int = 0
    dead: int = 0
    errors: list[str] = field(default_factory=list)


class OutboxSender(threading.Thread):
    def __init__(
        self,
        outbox: Outbox,
        api: ApiClient,
        clock: Clock | None = None,
        interval_sec: float = 1.0,
        on_fatal: Callable[[DeviceRejected], None] | None = None,
        max_batches: int = 20,
    ) -> None:
        super().__init__(name="outbox-sender", daemon=True)
        self.outbox = outbox
        self.api = api
        self._clock = clock or SystemClock()
        self.interval_sec = interval_sec
        self._on_fatal = on_fatal
        self._max_batches = max_batches
        self._stop_event = threading.Event()
        self._last_housekeeping = float("-inf")

    def stop(self) -> None:
        self._stop_event.set()

    def run(self) -> None:
        while not self._stop_event.is_set():
            try:
                self.send_once()
            except DeviceRejected as exc:
                log.error("device_rejected", reason=exc.human_reason)
                if self._on_fatal is not None:
                    self._on_fatal(exc)
                return
            except Exception as exc:  # keep the thread alive on unexpected errors
                log.error("outbox_sender_error", error=str(exc))
            self._clock.wait(self._stop_event, self.interval_sec)

    def flush(self, timeout_sec: float = 5.0) -> None:
        """Shutdown: try to send what is due (bounded by `timeout_sec`)."""
        deadline = self._clock.monotonic() + timeout_sec
        while self._clock.monotonic() < deadline:
            report = self.send_once()
            if report.sent == 0 or report.retried:
                return

    def send_once(self) -> SendReport:
        """Send due batches of every kind; raises DeviceRejected (fatal)."""
        now = self._clock.time()
        if now - self._last_housekeeping >= HOUSEKEEPING_EVERY_SEC:
            self._last_housekeeping = now
            self.outbox.purge_expired(now)
            self.outbox.enforce_size_limit()
        report = SendReport()
        for kind in KINDS:
            for _ in range(self._max_batches):
                batch = self.outbox.due(kind, BATCH_LIMIT)
                if not batch:
                    break
                if not self._send_batch(kind, batch, report):
                    break  # transient failure: try again later
        return report

    def _send_batch(self, kind: str, batch: list[OutboxItem], report: SendReport) -> bool:
        items = [item.payload for item in batch]
        ids = [item.id for item in batch]
        try:
            data = self._post(kind, items)
        except DeviceRejected:
            raise
        except ApiError as exc:
            if exc.retryable:
                self.outbox.retry(ids)
                report.retried += len(ids)
                report.errors.append(f"{kind}: {exc.status} {exc.code}")
                log.warning("outbox_send_failed", kind=kind, status=exc.status, code=exc.code)
                return False
            self.outbox.dead_letter(ids, f"http_{exc.status}:{exc.code}")
            report.dead += len(ids)
            return True
        rejected = {
            str(r.get("uuid")): str(r.get("reason") or "rejected")
            for r in data.get("rejected", [])
            if isinstance(r, dict)
        }
        if rejected:
            by_reason: dict[str, list[int]] = {}
            for item in batch:
                if item.uuid in rejected:
                    by_reason.setdefault(rejected[item.uuid], []).append(item.id)
            for reason, rejected_ids in by_reason.items():
                self.outbox.dead_letter(rejected_ids, reason)
                report.rejected += len(rejected_ids)
        self.outbox.ack([item.id for item in batch if item.uuid not in rejected])
        report.sent += len(batch) - len(rejected)
        return True

    def _post(self, kind: str, items: list[dict[str, Any]]) -> dict[str, Any]:
        if kind == "observations":
            return self.api.post_observations(items)
        return self.api.post_flow(items)
