"""SyncWorker: config poll (30 s, ETag), commands (5 s), heartbeat (30 s), degraded-model retry
(docs/04-cv-edge.md section 3). `step()` runs whatever is due, so tests drive it with FakeClock."""

from __future__ import annotations

import threading
from collections.abc import Callable
from dataclasses import dataclass

import structlog

from .agent import Agent
from .api_client import ApiError, DeviceRejected

log = structlog.get_logger(__name__)

CONFIG_EVERY_SEC = 30.0
DETECTOR_RETRY_SEC = 300.0
ADAPTIVE_EVERY_SEC = 10.0


@dataclass
class _Task:
    name: str
    every: float
    fn: Callable[[], None]
    next_at: float = 0.0


class SyncWorker(threading.Thread):
    def __init__(
        self,
        agent: Agent,
        poll_interval_sec: float = 5.0,
        heartbeat_interval_sec: float = 30.0,
        config_interval_sec: float = CONFIG_EVERY_SEC,
        tick_sec: float = 1.0,
    ) -> None:
        super().__init__(name="sync", daemon=True)
        self.agent = agent
        self.commands = agent.commands
        self.tick_sec = tick_sec
        self._clock = agent.clock
        now = self._clock.monotonic()
        self._tasks = [
            _Task("config", config_interval_sec, self._poll_config, now),
            _Task("commands", poll_interval_sec, self._poll_commands, now),
            _Task("heartbeat", heartbeat_interval_sec, self._heartbeat, now),
            _Task("adaptive", ADAPTIVE_EVERY_SEC, self._adapt, now + ADAPTIVE_EVERY_SEC),
            _Task("detector", DETECTOR_RETRY_SEC, self._retry_detector, now + DETECTOR_RETRY_SEC),
        ]

    # --- loop ------------------------------------------------------------------------------------
    def run(self) -> None:
        while not self.agent.stop_event.is_set():
            self.step()
            self._clock.wait(self.agent.stop_event, self.tick_sec)

    def step(self) -> None:
        now = self._clock.monotonic()
        for task in self._tasks:
            if now < task.next_at:
                continue
            task.next_at = now + task.every
            self._guard(task)
            if self.agent.stop_event.is_set():
                return

    def _guard(self, task: _Task) -> None:
        try:
            task.fn()
        except DeviceRejected as exc:
            self.agent.on_fatal(exc)
        except ApiError as exc:
            log.warning("sync_failed", task=task.name, status=exc.status, code=exc.code)
        except Exception as exc:  # a broken task must not kill the loop
            log.error("sync_error", task=task.name, error=str(exc))

    def _due_now(self, name: str) -> None:
        for task in self._tasks:
            if task.name == name:
                task.next_at = 0.0

    # --- tasks -----------------------------------------------------------------------------------
    def _poll_config(self) -> None:
        self.agent.sync_config()

    def _poll_commands(self) -> None:
        self.commands.poll()

    def _heartbeat(self) -> None:
        answer = self.agent.api.post_heartbeat(self.agent.heartbeat_body())
        known = self.agent.config.config_version if self.agent.config else None
        version = answer.get("config_version")
        if isinstance(version, int) and version != known:
            self.agent.sync_config()  # do not wait for the next 30 s poll
        pending = answer.get("commands_pending")
        if isinstance(pending, int) and pending > 0:
            self._due_now("commands")

    def _adapt(self) -> None:
        self.agent.adapt_fps()

    def _retry_detector(self) -> None:
        if self.agent.detector is None and self.agent.config is not None:
            self.agent.retry_detector()
