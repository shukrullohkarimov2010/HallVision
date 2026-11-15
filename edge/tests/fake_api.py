"""In-process fake of the edge API on top of httpx.MockTransport (no network)."""

from __future__ import annotations

import json
from collections.abc import Callable
from typing import Any

import httpx

from hallvision_edge.api_client import ApiClient
from hallvision_edge.clock import Clock, iso_utc

Handler = Callable[[httpx.Request], httpx.Response]


def error(status: int, code: str, details: dict[str, Any] | None = None) -> httpx.Response:
    return httpx.Response(
        status, json={"error": {"code": code, "message": code, "details": details or {}}}
    )


def ok(data: Any, headers: dict[str, str] | None = None) -> httpx.Response:
    return httpx.Response(200, json={"data": data}, headers=headers)


class FakeApi:
    def __init__(self, clock: Clock, skew_sec: float = 0.0) -> None:
        self.clock = clock
        self.skew_sec = skew_sec
        self.routes: dict[tuple[str, str], Handler | list[Handler]] = {}
        self.requests: list[httpx.Request] = []

    def on(self, method: str, path: str, *handlers: Handler) -> None:
        """Handlers are used in order; the last one repeats."""
        self.routes[(method, path)] = list(handlers) if len(handlers) > 1 else handlers[0]

    def handle(self, request: httpx.Request) -> httpx.Response:
        self.requests.append(request)
        path = request.url.path.removeprefix("/api/edge/v1")
        route = self.routes.get((request.method, path))
        if route is None:
            route = self.routes.get((request.method, "*"))
        if route is None:
            resp = error(404, "not_found")
        elif isinstance(route, list):
            resp = route.pop(0)(request) if len(route) > 1 else route[0](request)
        else:
            resp = route(request)
        resp.headers["X-Server-Time"] = iso_utc(self.clock.time() + self.skew_sec)
        return resp

    def calls(self, method: str, path: str) -> list[httpx.Request]:
        return [
            r
            for r in self.requests
            if r.method == method and r.url.path.removeprefix("/api/edge/v1") == path
        ]

    def client(self, token: str | None = "hv_5_secret") -> ApiClient:
        transport = httpx.MockTransport(self.handle)
        return ApiClient("http://api.test", token=token, transport=transport, clock=self.clock)


def body(request: httpx.Request) -> Any:
    return json.loads(request.content or b"null")
