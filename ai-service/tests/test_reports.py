import json
import re
from collections.abc import Iterator
from types import SimpleNamespace
from typing import Any

import pytest
from fastapi.testclient import TestClient

from app.config import Settings, get_settings
from app.llm import AnthropicClient, LlmResult, build_llm_client, get_llm_client
from app.main import app

KEY = {"X-Internal-Key": "secret-key"}


@pytest.fixture(autouse=True)
def _env(monkeypatch: pytest.MonkeyPatch) -> Iterator[None]:
    monkeypatch.setenv("AI_SERVICE_KEY", "secret-key")
    monkeypatch.setenv("LLM_API_KEY", "")
    get_settings.cache_clear()
    yield
    app.dependency_overrides.clear()
    get_settings.cache_clear()


def payload(**over: Any) -> dict[str, Any]:
    base: dict[str, Any] = {
        "language": "ru",
        "period_type": "daily",
        "period_start": "2026-11-15",
        "period_end": "2026-11-15",
        "metrics": {
            "occupancy_pct": 32.5,
            "wait_avg_min": 3.8,
            "wait_p90_min": 7.3,
            "wait_exceeded_count": 4,
            "sessions_closed": 31,
            "guests_in": 96,
        },
        "comparison": {
            "occupancy_change_pct": 12.5,
            "wait_avg_change_pct": -4.0,
            "wait_exceeded_change_pct": 33.3,
            "guests_in_change_pct": 8.0,
        },
        "problem_hours": [
            {"hour": 13, "wait_exceeded_count": 3},
            {"hour": 19, "wait_exceeded_count": 1},
        ],
        "problem_tables": [{"number": "5", "wait_max_min": 12.5}],
        "anomalies": [{"metric": "wait", "label": "2026-11-15 13:00", "z": 2.4}],
    }
    base.update(over)
    return base


EMPTY: dict[str, Any] = {"problem_hours": [], "problem_tables": [], "anomalies": []}


def post(body: dict[str, Any]) -> Any:
    return TestClient(app).post("/reports/generate", headers=KEY, json=body)


def numbers(text: str) -> set[float]:
    text = re.sub(r"\b(\d{1,2}):00\b", r"\1", text)  # "13:00" is the passed hour 13
    return {float(m.replace(",", ".")) for m in re.findall(r"\d+(?:[.,]\d+)?", text)}


def abs_numbers(text: str) -> set[float]:
    return {abs(n) for n in numbers(text)}


@pytest.mark.parametrize("lang", ["ru", "tg", "en"])
def test_template_report_without_llm_key(lang: str) -> None:
    body = payload(language=lang)
    r = post(body)
    assert r.status_code == 200, r.text
    data = r.json()
    assert set(data) == {"text", "structured", "tokens_in", "tokens_out", "model", "source"}
    assert data["source"] == "template"
    assert data["tokens_in"] is None and data["tokens_out"] is None and data["model"] is None
    st = data["structured"]
    assert set(st) == {"highlights", "problems", "recommendations"}
    assert len(st["highlights"]) >= 2
    assert len(st["problems"]) >= 1
    assert len(st["recommendations"]) == 3
    assert 0 < len(data["text"]) <= 1200
    for item in st["highlights"] + st["problems"] + st["recommendations"]:
        assert item in data["text"]
    # only numbers that were passed in
    assert numbers(data["text"]) <= abs_numbers(json.dumps(body))


def test_template_languages_differ_and_use_proper_script() -> None:
    texts = {lang: post(payload(language=lang)).json()["text"] for lang in ("ru", "tg", "en")}
    assert len(set(texts.values())) == 3
    assert "Главное" in texts["ru"] and "Рекомендации" in texts["ru"]
    assert "Асосӣ" in texts["tg"] and "Тавсияҳо" in texts["tg"]
    assert "Highlights" in texts["en"] and "Recommendations" in texts["en"]
    assert "32,5%" in texts["ru"] and "32,5%" in texts["tg"] and "32.5%" in texts["en"]
    assert "+12,5%" in texts["ru"] and "-4%" in texts["ru"]


def test_template_is_deterministic_and_language_defaults_to_ru() -> None:
    body = payload()
    del body["language"]
    a, b = post(body).json(), post(body).json()
    assert a == b
    assert "Главное" in a["text"]


def test_worst_case_length_stays_within_1200() -> None:
    body = payload(
        problem_hours=[{"hour": h, "wait_exceeded_count": 100 + h} for h in range(24)],
        problem_tables=[{"number": f"T{i}", "wait_max_min": 100.5 + i} for i in range(50)],
        anomalies=[
            {"metric": "occupancy", "label": f"2026-11-15 {h}:00 long label", "z": -2.5}
            for h in range(30)
        ],
        period_type="weekly",
        period_end="2026-11-21",
    )
    for lang in ("ru", "tg", "en"):
        data = post({**body, "language": lang}).json()
        assert len(data["text"]) <= 1200
        assert data["structured"]["recommendations"]


def test_problem_ordering_and_top_three() -> None:
    body = payload(
        problem_hours=[
            {"hour": h, "wait_exceeded_count": c} for h, c in ((9, 1), (12, 5), (13, 5), (18, 2))
        ],
        problem_tables=[],
        anomalies=[],
    )
    text = post({**body, "language": "en"}).json()["text"]
    assert "12:00 (5), 13:00 (5), 18:00 (2)" in text
    assert "9:00" not in text


def test_no_data_and_no_problems() -> None:
    body = {
        "language": "en",
        "period_type": "daily",
        "period_start": "2026-11-15",
        "period_end": "2026-11-15",
        "metrics": {},
    }
    data = post(body).json()
    assert data["structured"]["highlights"] == ["Not enough data for the period."]
    assert data["structured"]["problems"] == ["No significant problems found."]
    assert len(data["structured"]["recommendations"]) == 3


def test_occupancy_recommendations() -> None:
    busy = post(payload(language="en", metrics={"occupancy_pct": 90}, **EMPTY)).json()
    assert any("high" in r for r in busy["structured"]["recommendations"])
    quiet = post(payload(language="en", metrics={"occupancy_pct": 10}, **EMPTY)).json()
    assert any("low" in r for r in quiet["structured"]["recommendations"])


# --------------------------------------------------------------------------- LLM (mocked)


class FakeLlm:
    def __init__(self, text: str) -> None:
        self.text = text
        self.calls: list[tuple[str, str]] = []

    def complete(self, system: str, user: str) -> LlmResult:
        self.calls.append((system, user))
        return LlmResult(text=self.text, tokens_in=321, tokens_out=123, model="fake-model")


def test_mocked_llm_path_passes_tokens_and_renders_text() -> None:
    answer = json.dumps(
        {
            "highlights": ["Occupancy 32.5%"],
            "problems": ["4 wait exceedances"],
            "recommendations": ["Add staff at 13:00", "Check table 5", "Review threshold"],
        }
    )
    fake = FakeLlm("```json\n" + answer + "\n```")
    app.dependency_overrides[get_llm_client] = lambda: fake
    r = post(payload(language="en"))
    assert r.status_code == 200, r.text
    data = r.json()
    assert data["source"] == "llm"
    assert (data["tokens_in"], data["tokens_out"], data["model"]) == (321, 123, "fake-model")
    assert data["structured"]["highlights"] == ["Occupancy 32.5%"]
    assert len(data["structured"]["recommendations"]) == 3
    assert "Occupancy 32.5%" in data["text"] and len(data["text"]) <= 1200
    system, user = fake.calls[0]
    assert "English" in system and "1200" in system
    sent = json.loads(user)
    assert sent["metrics"]["guests_in"] == 96
    assert "language" not in sent


def test_llm_non_json_answer_is_kept_as_clipped_text() -> None:
    app.dependency_overrides[get_llm_client] = lambda: FakeLlm("x" * 5000)
    data = post(payload()).json()
    assert data["source"] == "llm" and len(data["text"]) == 1200
    assert data["structured"] == {"highlights": [], "problems": [], "recommendations": []}
    assert data["tokens_in"] == 321


def test_llm_failure_falls_back_to_template(caplog: pytest.LogCaptureFixture) -> None:
    class Boom:
        def complete(self, system: str, user: str) -> LlmResult:
            raise RuntimeError("secret-llm-key leaked in message")

    app.dependency_overrides[get_llm_client] = lambda: Boom()
    r = post(payload())
    assert r.status_code == 200
    assert r.json()["source"] == "template"
    assert "secret-llm-key" not in caplog.text


def test_llm_client_selected_by_settings() -> None:
    assert build_llm_client(Settings(llm_api_key="")) is None
    assert build_llm_client(Settings(llm_api_key="k", llm_provider="unknown")) is None
    client = build_llm_client(
        Settings(llm_api_key="sk-secret", llm_provider="anthropic", llm_model="m")
    )
    assert isinstance(client, AnthropicClient) and client.model == "m"
    assert "sk-secret" not in repr(client)


def test_anthropic_adapter_maps_response_and_usage() -> None:
    seen: dict[str, Any] = {}

    class Messages:
        def create(self, **kwargs: Any) -> Any:
            seen.update(kwargs)
            return SimpleNamespace(
                content=[
                    SimpleNamespace(type="thinking", thinking="..."),
                    SimpleNamespace(type="text", text="hello "),
                    SimpleNamespace(type="text", text="world"),
                ],
                usage=SimpleNamespace(input_tokens=11, output_tokens=7),
            )

    fake_sdk = SimpleNamespace(messages=Messages())
    client = AnthropicClient("key", "model-x", client=fake_sdk)
    res = client.complete("sys", "usr")
    assert res == LlmResult(text="hello world", tokens_in=11, tokens_out=7, model="model-x")
    assert seen["model"] == "model-x" and seen["system"] == "sys"
    assert seen["messages"] == [{"role": "user", "content": "usr"}]
    assert seen["max_tokens"] > 0


def test_llm_key_in_env_selects_llm_path_with_real_adapter(monkeypatch: pytest.MonkeyPatch) -> None:
    # With a key the dependency yields the Anthropic adapter (network is never reached here).
    monkeypatch.setenv("LLM_API_KEY", "dummy")
    get_settings.cache_clear()
    assert isinstance(get_llm_client(get_settings()), AnthropicClient)


# --------------------------------------------------------------------------- validation


@pytest.mark.parametrize(
    "mutation",
    [
        {"language": "kk"},
        {"language": "de"},
        {"period_type": "monthly"},
        {"period_start": "not-a-date"},
        {"period_end": "2026-11-14"},  # before start
        {"metrics": {"occupancy_pct": 120}},
        {"metrics": {"wait_exceeded_count": -1}},
        {"problem_hours": [{"hour": 24, "wait_exceeded_count": 1}]},
        {"anomalies": [{"metric": "other", "label": "x", "z": 1}]},
        {"metrics": None},
    ],
)
def test_invalid_input_422(mutation: dict[str, Any]) -> None:
    assert post(payload(**mutation)).status_code == 422


def test_missing_required_fields_422() -> None:
    assert post({}).status_code == 422
    body = payload()
    del body["metrics"]
    assert post(body).status_code == 422


def test_internal_key_required() -> None:
    c = TestClient(app)
    assert c.post("/reports/generate", json=payload()).status_code == 401
    assert (
        c.post("/reports/generate", json=payload(), headers={"X-Internal-Key": "x"}).status_code
        == 401
    )
    # auth is checked before validation
    assert c.post("/reports/generate", json={}).status_code == 401
