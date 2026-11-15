"""`hv-edge` command line: run | activate | calibrate | selftest (implemented in later tasks)."""

from __future__ import annotations

import argparse
import sys
from collections.abc import Sequence

from . import __version__
from .logging_setup import configure_logging
from .settings import load_settings


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="hv-edge", description="HallVision edge agent (cameras -> observations -> cloud)"
    )
    parser.add_argument("--version", action="version", version=f"hv-edge {__version__}")
    sub = parser.add_subparsers(dest="command")

    sub.add_parser("run", help="run the agent")
    activate = sub.add_parser("activate", help="activate this device with a one-time code")
    activate.add_argument("--code", required=True, help="8-character activation code")
    calibrate = sub.add_parser("calibrate", help="evaluate ROI quality on a recorded video")
    calibrate.add_argument("--video", required=True)
    sub.add_parser("selftest", help="check camera, model, API and clock")
    return parser


def main(argv: Sequence[str] | None = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    if args.command is None:
        parser.print_help()
        return 0
    settings = load_settings()
    configure_logging(settings.log_level)
    print(f"hv-edge {args.command}: not implemented yet", file=sys.stderr)
    return 2


if __name__ == "__main__":
    raise SystemExit(main())
