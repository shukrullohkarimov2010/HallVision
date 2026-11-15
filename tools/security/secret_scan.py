"""Secret scan of the git-tracked files (T49, docs/08 section 7).

Stdlib only, so it runs anywhere `make lint` runs. Fails (exit 1) when a tracked file contains something that looks
like a real credential, when a real `.env` file is tracked, or when an `.env.example` carries a value for a secret key.
A line can be excused with the marker `secret-scan: allow` (used for documented fake fixtures only).

Usage: python tools/security/secret_scan.py [--root .]
"""

from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

PATTERNS: dict[str, re.Pattern[str]] = {
    "private key": re.compile(r"-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED )?PRIVATE KEY-----"),
    "aws access key": re.compile(r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b"),
    "google api key": re.compile(r"\bAIza[0-9A-Za-z_\-]{35}\b"),
    "github token": re.compile(r"\bgh[pousr]_[A-Za-z0-9]{36,}\b"),
    "slack token": re.compile(r"\bxox[abprs]-[A-Za-z0-9-]{10,}"),
    "laravel app key": re.compile(r"\bbase64:[A-Za-z0-9+/]{43}="),
    "sanctum token": re.compile(r"\b\d+\|[A-Za-z0-9]{40}\b"),
    "vapid/fcm private key json": re.compile(r'"private_key"\s*:\s*"[^"]{20,}'),
    "rtsp credentials": re.compile(r"rtsps?://[^\s:/@'\"]+:[^\s@'\"]+@"),
}

# Fake credentials live in tests and in the docs that describe them; RTSP examples are expected there.
TEST_PATHS = re.compile(r"(^|/)(tests?|__tests__|fixtures|factories)/|\.spec\.ts$|\.test\.ts$|(^|/)docs/|\.md$")
RELAXED_IN_TESTS = {"rtsp credentials", "sanctum token"}
# Documentation-style RTSP examples (UI hints, docstrings) are not credentials.
RTSP_PLACEHOLDER = re.compile(r"rtsps?://(?:user|username|login|\*+):(?:pass|password|\*+)@", re.IGNORECASE)

SECRET_ENV_KEY = re.compile(r"^(?P<key>[A-Z0-9_]*(?:KEY|SECRET|PASSWORD|TOKEN|CREDENTIALS)[A-Z0-9_]*)=(?P<value>.*)$")
# Keys whose names match but whose values are public, structural or references to other variables.
ENV_KEY_ALLOW = {"VAPID_PUBLIC_KEY", "VITE_VAPID_PUBLIC_KEY", "VITE_REVERB_APP_KEY", "REVERB_APP_KEY", "PUSHER_APP_KEY", "VITE_PUSHER_APP_KEY"}

SKIP_SUFFIXES = {".png", ".jpg", ".jpeg", ".gif", ".ico", ".mp4", ".webm", ".onnx", ".pt", ".woff", ".woff2", ".ttf", ".lock", ".zip"}
ALLOW_MARKER = "secret-scan: allow"


def tracked_files(root: Path) -> list[str]:
    out = subprocess.run(["git", "ls-files", "-z"], cwd=root, capture_output=True, check=True).stdout
    return [p for p in out.decode("utf-8").split("\0") if p]


def scan_text(path: str, text: str) -> list[str]:
    findings: list[str] = []
    in_tests = bool(TEST_PATHS.search(path))
    for lineno, line in enumerate(text.splitlines(), 1):
        if ALLOW_MARKER in line:
            continue
        for name, pattern in PATTERNS.items():
            if in_tests and name in RELAXED_IN_TESTS:
                continue
            if name == "rtsp credentials" and all(RTSP_PLACEHOLDER.match(m.group(0)) for m in pattern.finditer(line)):
                continue
            if pattern.search(line):
                findings.append(f"{path}:{lineno}: {name}")
    return findings


def scan_env_example(path: str, text: str) -> list[str]:
    findings: list[str] = []
    for lineno, line in enumerate(text.splitlines(), 1):
        m = SECRET_ENV_KEY.match(line.strip())
        if not m or m.group("key") in ENV_KEY_ALLOW:
            continue
        value = m.group("value").strip().strip('"').strip("'")
        if value and value.lower() != "null" and not value.startswith("${"):
            findings.append(f"{path}:{lineno}: .env.example must not carry a value for {m.group('key')}")
    return findings


def scan(root: Path) -> list[str]:
    findings: list[str] = []
    for rel in tracked_files(root):
        name = rel.rsplit("/", 1)[-1]
        if name == ".env" or (name.startswith(".env.") and name not in {".env.example", ".env.testing.example"}):
            findings.append(f"{rel}: a real env file is tracked by git")
            continue
        if Path(rel).suffix.lower() in SKIP_SUFFIXES or name in {"package-lock.json", "composer.lock", "uv.lock"}:
            continue
        file = root / rel
        if not file.is_file():
            continue
        try:
            text = file.read_text(encoding="utf-8")
        except (UnicodeDecodeError, OSError):
            continue
        findings += scan_text(rel, text)
        if name.startswith(".env") and name.endswith(".example"):
            findings += scan_env_example(rel, text)
    return findings


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--root", default=Path(__file__).resolve().parents[2], type=Path)
    args = parser.parse_args(argv)
    findings = scan(args.root)
    for f in findings:
        print(f)
    print(f"secret scan: {len(findings)} finding(s)")
    return 1 if findings else 0


if __name__ == "__main__":
    sys.exit(main())
