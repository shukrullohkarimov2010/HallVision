import pytest
from fastapi.testclient import TestClient

from app.config import get_settings
from app.main import app


@pytest.fixture(autouse=True)
def _key(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setenv("AI_SERVICE_KEY", "secret-key")
    get_settings.cache_clear()


def test_health_with_key() -> None:
    r = TestClient(app).get("/health", headers={"X-Internal-Key": "secret-key"})
    assert r.status_code == 200
    assert r.json() == {"status": "ok"}


def test_health_without_or_wrong_key() -> None:
    c = TestClient(app)
    assert c.get("/health").status_code == 401
    assert c.get("/health", headers={"X-Internal-Key": "nope"}).status_code == 401
