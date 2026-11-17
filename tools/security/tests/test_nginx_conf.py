"""Static check of the production nginx config (docs/08 section 7: security headers on nginx, upload limit, TLS)."""

import re
from pathlib import Path

CONF = (Path(__file__).resolve().parents[3] / "infra" / "nginx" / "hallvision.conf").read_text(encoding="utf-8")

REQUIRED_HEADERS = [
    "Strict-Transport-Security",
    "X-Content-Type-Options",
    "X-Frame-Options",
    "Referrer-Policy",
    "Permissions-Policy",
]


def _tls_server() -> str:
    start = CONF.index("listen 443")
    end = CONF.index("server {", start) if "server {" in CONF[start:] else len(CONF)
    return CONF[start:end]


def _location_blocks(server: str) -> list[str]:
    return re.findall(r"location [^{]*\{(.*?)\n    \}", server, flags=re.DOTALL)


def test_server_level_security_headers() -> None:
    server = _tls_server()
    for header in REQUIRED_HEADERS:
        assert re.search(rf'add_header {header} ".+" always;', server), header


def test_locations_with_own_add_header_repeat_all_headers() -> None:
    # nginx: a location that declares any add_header does not inherit the server-level ones.
    for block in _location_blocks(_tls_server()):
        if "add_header" not in block:
            continue
        for header in REQUIRED_HEADERS:
            assert f"add_header {header} " in block, f"{header} missing in a location with its own add_header"
        assert "Content-Security-Policy" in block


def test_tls_and_limits() -> None:
    assert "ssl_protocols       TLSv1.2 TLSv1.3;" in CONF
    assert re.search(r"client_max_body_size\s+2m;", CONF)
    assert "server_tokens off;" in CONF
    assert "return 301 https://" in CONF
    assert "frame-ancestors 'none'" in CONF
