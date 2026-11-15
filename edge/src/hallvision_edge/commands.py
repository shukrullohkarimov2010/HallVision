"""Execution of cloud commands (docs/03-api.md section 10, `GET /commands`).

restart_camera | refresh_config | snapshot | test_camera are handled here; `capture_clip` is
registered by the clip worker (T36). Anything else is answered with `failed`."""

from __future__ import annotations

from collections import OrderedDict
from collections.abc import Callable
from typing import TYPE_CHECKING, Any

import structlog

from .api_client import ApiError, DeviceRejected
from .config import CameraConfig
from .logging_setup import redact
from .snapshots import upload_snapshot

if TYPE_CHECKING:
    from .agent import Agent

log = structlog.get_logger(__name__)

# (status, result): status is `done` or `failed`
Outcome = tuple[str, dict[str, Any]]
Handler = Callable[[dict[str, Any]], Outcome]

TEST_CAMERA_TIMEOUT_SEC = 5.0
SNAPSHOT_WAIT_SEC = 5.0
REMEMBER_LAST = 200


def failed(error: str, **extra: Any) -> Outcome:
    return "failed", {"error": error, **extra}


class CommandExecutor:
    def __init__(self, agent: Agent) -> None:
        self.agent = agent
        self.handlers: dict[str, Handler] = {
            "restart_camera": self.restart_camera,
            "refresh_config": self.refresh_config,
            "snapshot": self.snapshot,
            "test_camera": self.test_camera,
        }
        self.async_types: set[str] = {"snapshot", "test_camera"}
        # command id -> outcome (None while running): redelivered commands are not run twice
        self._seen: OrderedDict[int, Outcome | None] = OrderedDict()

    def register(self, command_type: str, handler: Handler, is_async: bool = True) -> None:
        self.handlers[command_type] = handler
        if is_async:
            self.async_types.add(command_type)

    # --- dispatch --------------------------------------------------------------------------------
    def poll(self) -> int:
        """`GET /commands` and execute what arrived; returns how many commands were received."""
        commands = self.agent.api.get_commands()
        for cmd in commands:
            self.handle(cmd)
        return len(commands)

    def handle(self, cmd: dict[str, Any]) -> None:
        cmd_id = int(cmd["id"])
        if cmd_id in self._seen:
            outcome = self._seen[cmd_id]
            if outcome is not None:  # server redelivered: our answer got lost, repeat it
                self._report(cmd_id, outcome)
            return
        self._seen[cmd_id] = None
        while len(self._seen) > REMEMBER_LAST:
            self._seen.popitem(last=False)
        ctype = str(cmd.get("type"))
        raw = cmd.get("payload")
        payload: dict[str, Any] = raw if isinstance(raw, dict) else {}
        if ctype in self.async_types:
            self.agent.run_async(lambda: self._run(cmd_id, ctype, payload))
        else:
            self._run(cmd_id, ctype, payload)

    def _run(self, cmd_id: int, ctype: str, payload: dict[str, Any]) -> None:
        handler = self.handlers.get(ctype)
        if handler is None:
            outcome = failed("unsupported_command", type=ctype)
        else:
            try:
                outcome = handler(payload)
            except DeviceRejected as exc:
                self.agent.on_fatal(exc)
                return
            except Exception as exc:  # a command must always get an answer
                log.error("command_failed", command_id=cmd_id, type=ctype, error=redact(str(exc)))
                outcome = failed(type(exc).__name__, message=redact(str(exc))[:500])
        self._seen[cmd_id] = outcome
        self._report(cmd_id, outcome)

    def _report(self, cmd_id: int, outcome: Outcome) -> None:
        status, result = outcome
        try:
            self.agent.api.post_command_result(cmd_id, status, result)
        except DeviceRejected as exc:
            self.agent.on_fatal(exc)
        except ApiError as exc:
            # the server hands the command out again after 120 s; the stored outcome is re-sent
            log.warning("command_result_not_sent", command_id=cmd_id, status=exc.status)

    # --- handlers --------------------------------------------------------------------------------
    def restart_camera(self, payload: dict[str, Any]) -> Outcome:
        rt = self.agent.cameras.get(int(payload.get("camera_id", 0)))
        if rt is None:
            return failed("unknown_camera")
        rt.capture.request_restart()
        return "done", {}

    def refresh_config(self, payload: dict[str, Any]) -> Outcome:
        self.agent.sync_config(force=True)
        version = self.agent.config.config_version if self.agent.config else None
        return "done", {"config_version": version}

    def snapshot(self, payload: dict[str, Any]) -> Outcome:
        camera_id = int(payload.get("camera_id", 0))
        rt = self.agent.cameras.get(camera_id)
        if rt is None:
            return failed("unknown_camera")
        frame = rt.ring.latest()
        deadline = self.agent.clock.monotonic() + SNAPSHOT_WAIT_SEC
        while frame is None and self.agent.clock.monotonic() < deadline:
            self.agent.clock.sleep(0.2)
            frame = rt.ring.latest()
        if frame is None:
            return failed("no_frame")
        blurrer = self.agent.blurrer_for_snapshots()
        size = upload_snapshot(self.agent.api, camera_id, frame.image, blurrer)
        return "done", {"bytes": size}

    def test_camera(self, payload: dict[str, Any]) -> Outcome:
        """Open the camera for a few seconds: `done {online, resolution}` or `failed` (unreachable).
        A camera the agent does not know yet (just created in the cabinet) triggers a config
        refresh first."""
        camera_id = int(payload.get("camera_id", 0))
        cam = self._camera_config(camera_id)
        if cam is None:
            self.agent.sync_config(force=True)
            cam = self._camera_config(camera_id)
        if cam is None:
            return failed("unknown_camera", online=False)
        rt = self.agent.cameras.get(camera_id)
        frame = rt.ring.latest() if rt is not None else None
        if frame is not None and not rt.capture.is_stale():  # type: ignore[union-attr]
            return "done", {"online": True, "resolution": {"w": frame.width, "h": frame.height}}
        return self._probe(cam)

    def _camera_config(self, camera_id: int) -> CameraConfig | None:
        config = self.agent.config
        return config.camera(camera_id) if config is not None else None

    def _probe(self, cam: CameraConfig) -> Outcome:
        source = self.agent.open_source(cam)
        clock = self.agent.clock
        try:
            source.open()
            deadline = clock.monotonic() + TEST_CAMERA_TIMEOUT_SEC
            while clock.monotonic() < deadline:
                image = source.read()
                if image is not None:
                    h, w = image.shape[:2]
                    return "done", {"online": True, "resolution": {"w": int(w), "h": int(h)}}
                clock.sleep(0.2)
            return failed("no_frames", online=False)
        except Exception as exc:  # SourceError / OSError: message has no credentials
            return failed("unreachable", online=False, message=redact(str(exc))[:300])
        finally:
            source.close()
