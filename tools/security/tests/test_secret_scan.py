import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import secret_scan  # noqa: E402


def test_flags_real_looking_credentials() -> None:
    text = "\n".join([
        "-----BEGIN RSA PRIVATE KEY-----",  # secret-scan: allow
        "aws = 'AKIAABCDEFGHIJKLMNOP'",  # secret-scan: allow
        "APP_KEY=base64:" + "A" * 43 + "=",
        "url = 'rtsp://admin:Hunter2-real@10.0.0.5/live'",
    ])
    found = secret_scan.scan_text("backend/app/Thing.php", text)
    assert [f.split(": ", 1)[1] for f in found] == ["private key", "aws access key", "laravel app key", "rtsp credentials"]


def test_ignores_placeholders_tests_and_allow_marker() -> None:
    assert secret_scan.scan_text("web/src/Hint.vue", "'rtsp://user:pass@IP:554/stream1'") == []
    assert secret_scan.scan_text("backend/tests/Feature/CameraTest.php", "'rtsp://admin:s3cret@10.0.0.1/s'") == []
    assert secret_scan.scan_text("backend/app/X.php", "'rtsp://a:b@h/s' // secret-scan: allow") == []


def test_env_example_values() -> None:
    text = "DB_PASSWORD=\nMAIL_PASSWORD=null\nAWS_SECRET_ACCESS_KEY=abc\nVAPID_PUBLIC_KEY=BPublic\nAPP_NAME=HallVision\n"
    found = secret_scan.scan_env_example("backend/.env.example", text)
    assert found == ["backend/.env.example:3: .env.example must not carry a value for AWS_SECRET_ACCESS_KEY"]


def test_repository_is_clean() -> None:
    assert secret_scan.scan(Path(__file__).resolve().parents[3]) == []
