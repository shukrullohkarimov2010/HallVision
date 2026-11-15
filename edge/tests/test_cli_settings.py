from pathlib import Path

import pytest

from hallvision_edge.cli import build_parser, main
from hallvision_edge.logging_setup import redact
from hallvision_edge.settings import load_settings


def test_help_exits_zero(capsys: pytest.CaptureFixture[str]) -> None:
    with pytest.raises(SystemExit) as exc:
        build_parser().parse_args(["--help"])
    assert exc.value.code == 0
    assert "hv-edge" in capsys.readouterr().out


def test_no_command_prints_help(capsys: pytest.CaptureFixture[str]) -> None:
    assert main([]) == 0
    assert "activate" in capsys.readouterr().out


def test_settings_env_overrides_yaml(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    cfg = tmp_path / "edge.yaml"
    cfg.write_text("api_url: http://yaml.example\nlog_level: DEBUG\n", encoding="utf-8")
    monkeypatch.setenv("HV_LOG_LEVEL", "WARNING")
    s = load_settings(cfg)
    assert s.api_url == "http://yaml.example"
    assert s.log_level == "WARNING"
    assert s.providers == ["CPUExecutionProvider"]


def test_redact_masks_rtsp_credentials() -> None:
    assert redact("open rtsp://admin:secret@10.0.0.5:554/s1 failed") == (
        "open rtsp://***@10.0.0.5:554/s1 failed"
    )
