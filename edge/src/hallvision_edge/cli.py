"""`hv-edge` command line: run | activate | calibrate | selftest | logs."""

from __future__ import annotations

import argparse
import sys
from collections.abc import Sequence

from . import __version__
from .api_client import ApiClient, ApiError, DeviceRejected
from .logging_setup import configure_logging
from .settings import Settings, load_settings
from .state import DeviceState, StateStore


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="hv-edge", description="HallVision edge agent (cameras -> observations -> cloud)"
    )
    parser.add_argument("--version", action="version", version=f"hv-edge {__version__}")
    sub = parser.add_subparsers(dest="command")

    run = sub.add_parser("run", help="run the agent")
    run.add_argument("--dev", action="store_true", help="development mode (video files)")
    run.add_argument(
        "--speed", type=float, default=1.0, help="playback speed of file cameras (with --dev)"
    )
    activate = sub.add_parser("activate", help="activate this device with a one-time code")
    activate.add_argument("--code", required=True, help="8-character activation code")
    calibrate = sub.add_parser("calibrate", help="report ROI quality of a camera")
    calibrate.add_argument("--camera", type=int, required=True, help="camera id from the cabinet")
    calibrate.add_argument("--seconds", type=float, default=60.0)
    calibrate.add_argument("--video", help="analyse this recorded file instead of the live camera")
    sub.add_parser("selftest", help="check API, model, every camera, disk and clock")
    logs = sub.add_parser("logs", help="show the agent log")
    logs.add_argument("--tail", action="store_true", help="last lines only")
    logs.add_argument("-n", type=int, default=100, help="number of lines with --tail")
    return parser


def make_api(settings: Settings, token: str | None) -> ApiClient:
    return ApiClient(settings.api_url, token=token)


def cmd_activate(settings: Settings, code: str) -> int:
    """`hv-edge activate --code K7M2QXPD`: exchange the one-time code for the device token."""
    import platform
    import socket

    capabilities = {"gpu": any("CUDA" in p or "Tensorrt" in p for p in settings.providers),
                    "onnx_providers": settings.providers}  # fmt: skip
    api = make_api(settings, None)
    try:
        data = api.activate(
            code.strip().upper(), socket.gethostname() or platform.node(), capabilities
        )
    except ApiError as exc:
        print(f"activation failed: {exc.code} ({exc.message})", file=sys.stderr)
        return 1
    finally:
        api.close()
    StateStore(settings.data_dir).save_device(
        DeviceState(
            device_id=int(data["device_id"]),
            device_token=str(data["device_token"]),
            poll_interval_sec=int(data.get("poll_interval_sec", 5)),
            heartbeat_interval_sec=int(data.get("heartbeat_interval_sec", 30)),
        )
    )
    print(f"device {data['device_id']} activated; start the agent with `hv-edge run`")
    return 0


def _api_and_store(settings: Settings) -> tuple[ApiClient | None, StateStore]:
    store = StateStore(settings.data_dir)
    device = store.load_device()
    return (make_api(settings, device.device_token) if device else None), store


def cmd_selftest(settings: Settings) -> int:
    from .capture import make_source
    from .detect import ModelStore, load_detector
    from .selftest import has_failures, load_config, render, run_selftest

    api, store = _api_and_store(settings)
    config, api_check = load_config(api, store)
    models = ModelStore(settings.data_dir / "models")
    checks = run_selftest(
        config,
        api_check,
        settings.data_dir,
        lambda spec: load_detector(spec, models, settings.providers),
        make_source,
    )
    if api is not None:
        api.close()
    print(render(checks))
    return 1 if has_failures(checks) else 0


def cmd_calibrate(settings: Settings, camera_id: int, seconds: float, video: str | None) -> int:
    from .calibrate import run_calibration
    from .capture import FileSource, FrameSource, make_source
    from .detect import ModelStore, load_detector
    from .selftest import load_config

    api, store = _api_and_store(settings)
    config, api_check = load_config(api, store)
    if api is not None:
        api.close()
    camera = config.camera(camera_id) if config is not None else None
    if config is None or camera is None:
        print(f"camera {camera_id} is not in the config ({api_check.detail})", file=sys.stderr)
        return 1
    detector, reason = load_detector(
        config.model.detector, ModelStore(settings.data_dir / "models"), settings.providers
    )
    if detector is None:
        print(f"model is not available: {reason}", file=sys.stderr)
        return 1
    source: FrameSource
    source_fps: float | None = None
    if video:
        file_source = FileSource(video, loop=False, speed=1000.0)
        file_source.open()
        source_fps = file_source.source_fps
        file_source.close()
        source = file_source
    else:
        source = make_source(camera)
    report = run_calibration(
        camera, config.settings, detector, source, seconds, source_fps=source_fps
    )
    print(report.render())
    return 0 if report.frames > 0 else 1


def cmd_logs(settings: Settings, tail: bool, lines: int) -> int:
    path = settings.data_dir / "logs" / "edge.log"
    if not path.is_file():
        print(
            f"no log file at {path}; under Docker use `docker logs hv-edge`, under systemd "
            "`journalctl -u hv-edge -f`",
            file=sys.stderr,
        )
        return 1
    text = path.read_text(encoding="utf-8", errors="replace").splitlines()
    print(chr(10).join(text[-lines:] if tail else text))
    return 0


def cmd_run(settings: Settings, speed: float = 1.0) -> int:
    """`hv-edge run`: cameras -> observations -> cloud, until SIGTERM/SIGINT or a rejected token."""
    import signal

    from .agent import Agent
    from .capture import make_source
    from .clock import SystemClock
    from .sync import SyncWorker

    store = StateStore(settings.data_dir)
    device = store.load_device()
    if device is None:
        print("device is not activated: run `hv-edge activate --code <CODE>`", file=sys.stderr)
        return 1
    clock = SystemClock()
    api = make_api(settings, device.device_token)
    agent = Agent(settings, api, clock, source_factory=lambda cam: make_source(cam, clock, speed))

    def _terminate(_signum: int, _frame: object) -> None:
        agent.stop_event.set()

    signal.signal(signal.SIGINT, _terminate)
    if hasattr(signal, "SIGTERM"):
        signal.signal(signal.SIGTERM, _terminate)
    try:
        agent.sync_config()
    except DeviceRejected as exc:
        print(f"stopped: {exc.human_reason}", file=sys.stderr)
        return 1
    except ApiError as exc:
        print(f"cloud unreachable ({exc.code}); starting from the cached config", file=sys.stderr)
    agent.start()
    SyncWorker(
        agent,
        poll_interval_sec=device.poll_interval_sec,
        heartbeat_interval_sec=device.heartbeat_interval_sec,
    ).start()
    agent.stop_event.wait()
    fatal = agent.fatal
    agent.stop()
    if fatal is not None:
        print(f"stopped: {fatal.human_reason}", file=sys.stderr)
        return 1
    return 0


def main(argv: Sequence[str] | None = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    if args.command is None:
        parser.print_help()
        return 0
    settings = load_settings()
    log_file = settings.data_dir / "logs" / "edge.log" if args.command == "run" else None
    configure_logging(settings.log_level, log_file)
    if args.command == "selftest":
        return cmd_selftest(settings)
    if args.command == "calibrate":
        return cmd_calibrate(settings, args.camera, args.seconds, args.video)
    if args.command == "logs":
        return cmd_logs(settings, args.tail, args.n)
    if args.command == "run":
        return cmd_run(settings, args.speed if args.dev else 1.0)
    if args.command == "activate":
        return cmd_activate(settings, args.code)
    print(f"hv-edge {args.command}: not implemented yet", file=sys.stderr)
    return 2


if __name__ == "__main__":
    raise SystemExit(main())
