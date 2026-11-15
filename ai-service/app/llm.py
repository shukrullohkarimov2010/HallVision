"""Thin LLM adapter. Tests inject a fake client; the real one wraps the Anthropic SDK."""

from __future__ import annotations

from dataclasses import dataclass
from typing import Any, Protocol

from fastapi import Depends

from .config import Settings, get_settings

DEFAULT_ANTHROPIC_MODEL = "claude-sonnet-5-5"
MAX_OUTPUT_TOKENS = 1024
REQUEST_TIMEOUT_SECONDS = 30.0


@dataclass(frozen=True)
class LlmResult:
    text: str
    tokens_in: int
    tokens_out: int
    model: str


class LlmClient(Protocol):
    def complete(self, system: str, user: str) -> LlmResult: ...


class AnthropicClient:
    """Anthropic Messages API. The key is only held in the SDK client and never logged."""

    def __init__(self, api_key: str, model: str = "", client: Any | None = None) -> None:
        self.model = model or DEFAULT_ANTHROPIC_MODEL
        self._client: Any
        if client is not None:
            self._client = client
        else:
            import anthropic

            self._client = anthropic.Anthropic(
                api_key=api_key, timeout=REQUEST_TIMEOUT_SECONDS, max_retries=1
            )

    def __repr__(self) -> str:
        return f"AnthropicClient(model={self.model!r})"

    def complete(self, system: str, user: str) -> LlmResult:
        resp = self._client.messages.create(
            model=self.model,
            max_tokens=MAX_OUTPUT_TOKENS,
            system=system,
            messages=[{"role": "user", "content": user}],
        )
        text = "".join(block.text for block in resp.content if getattr(block, "type", "") == "text")
        return LlmResult(
            text=text,
            tokens_in=int(resp.usage.input_tokens),
            tokens_out=int(resp.usage.output_tokens),
            model=self.model,
        )


def build_llm_client(settings: Settings) -> LlmClient | None:
    """None when no key is configured (template report) or the provider is not supported."""
    if not settings.llm_api_key:
        return None
    if settings.llm_provider.lower() == "anthropic":
        return AnthropicClient(settings.llm_api_key, settings.llm_model)
    return None


def get_llm_client(settings: Settings = Depends(get_settings)) -> LlmClient | None:
    return build_llm_client(settings)
