#!/usr/bin/env python3
"""Synthetic camera video for demos and CI (docs/04-cv-edge.md section 12, docs/08 section 2).

Draws a top-down hall with the demo tables (the same rectangles as the ROIs of DemoSeeder) and coloured boxes as
"people" that sit down and leave according to a YAML scenario (the `steps` format of sim_events.py). It does not try
to look real: the edge tests use FakeDetector with the same boxes, so the whole pipeline runs without ML.

Usage:  python make_test_video.py --out ../../data/demo/hall.mp4 --seconds 120 [--fps 3] [--scenario scenarios/waiting_alert.yaml]
The output is generated, never committed (docs/08 section 2).
"""

from __future__ import annotations

import argparse
import sys
from pathlib import Path

import cv2
import numpy as np
import yaml

from sim_events import Step, parse_steps

WIDTH, HEIGHT = 960, 540

# Same layout as the hall ROIs of DemoSeeder: table -> (col, row) on a 5x2 grid.
GRID = {
    "T01": (0, 0),
    "T02": (1, 0),
    "T03": (2, 0),
    "T04": (3, 0),
    "B1": (4, 0),
    "T05": (0, 1),
    "T06": (1, 1),
    "T07": (2, 1),
    "T08": (3, 1),
    "B2": (4, 1),
}


def roi(table: str) -> tuple[float, float, float, float]:
    """Normalised (x0, y0, x1, y1) of a table ROI."""
    col, row = GRID[table]
    x0 = 0.04 + col * 0.19
    y0 = 0.30 + row * 0.32
    return x0, y0, x0 + 0.16, y0 + 0.26


def state_at(steps: list[Step], t: float) -> dict[str, Step]:
    """The last step of every table at scenario second t."""
    current: dict[str, Step] = {}
    for s in steps:
        if s.at > t:
            break
        current[s.table] = s
    return current


def person_boxes(table: str, guests: int, staff: int) -> list[tuple[int, int, int, int, tuple[int, int, int]]]:
    """Pixel boxes (x0, y0, x1, y1, BGR colour) of the people at a table: guests grey, staff in a blue uniform."""
    x0, y0, x1, y1 = roi(table)
    boxes = []
    for i in range(guests + staff):
        cx = x0 + (x1 - x0) * (0.15 + 0.7 * ((i % 3) / 2 if guests + staff > 1 else 0.5))
        cy = y0 + (y1 - y0) * (0.30 if i < 3 else 0.75)
        w, h = 0.03, 0.10
        colour = (200, 90, 30) if i >= guests else (170, 170, 170)  # BGR: blue-ish uniform for staff
        boxes.append((int((cx - w / 2) * WIDTH), int((cy - h / 2) * HEIGHT), int((cx + w / 2) * WIDTH), int((cy + h / 2) * HEIGHT), colour))
    return boxes


def render(steps: list[Step], t: float) -> np.ndarray:
    frame = np.full((HEIGHT, WIDTH, 3), 52, dtype=np.uint8)
    current = state_at(steps, t)
    for table in GRID:
        x0, y0, x1, y1 = roi(table)
        p0, p1 = (int(x0 * WIDTH), int(y0 * HEIGHT)), (int(x1 * WIDTH), int(y1 * HEIGHT))
        cv2.rectangle(frame, p0, p1, (90, 70, 50), -1)  # the table top
        cv2.putText(frame, table, (p0[0] + 4, p0[1] + 18), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (230, 230, 230), 1)
        step = current.get(table)
        if step is None:
            continue
        if step.tableware:
            cv2.circle(frame, ((p0[0] + p1[0]) // 2, (p0[1] + p1[1]) // 2), 10, (240, 240, 240), -1)  # a plate
        for bx0, by0, bx1, by1, colour in person_boxes(table, step.people - step.staff, step.staff):
            cv2.rectangle(frame, (bx0, by0), (bx1, by1), colour, -1)
    cv2.putText(frame, f"t={t:6.1f}s", (10, HEIGHT - 12), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (200, 200, 200), 1)
    return frame


def write_video(out: Path, steps: list[Step], seconds: float, fps: float) -> int:
    out.parent.mkdir(parents=True, exist_ok=True)
    writer = cv2.VideoWriter(str(out), cv2.VideoWriter_fourcc(*"mp4v"), fps, (WIDTH, HEIGHT))
    if not writer.isOpened():
        raise SystemExit(f"cannot write {out}")
    frames = int(seconds * fps)
    for i in range(frames):
        writer.write(render(steps, i / fps))
    writer.release()
    return frames


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description="Generate a synthetic hall video")
    p.add_argument("--out", default=str(Path(__file__).resolve().parents[2] / "data" / "demo" / "hall.mp4"))
    p.add_argument("--seconds", type=float, default=120)
    p.add_argument("--fps", type=float, default=3)
    p.add_argument("--scenario", default=str(Path(__file__).with_name("scenarios") / "waiting_alert.yaml"))
    args = p.parse_args(argv)

    scenario = yaml.safe_load(Path(args.scenario).read_text(encoding="utf-8")) or {}
    steps = [s for s in parse_steps(scenario.get("steps") or []) if s.table in GRID]
    frames = write_video(Path(args.out), steps, args.seconds, args.fps)
    print(f"{args.out}: {frames} frames, {args.fps:g} fps")
    return 0


if __name__ == "__main__":
    sys.exit(main())
