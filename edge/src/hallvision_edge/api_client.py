"""HTTP client for `/api/edge/v1` (docs/03-api.md section 10): Bearer token, retries for transient
errors, clock skew from `X-Server-Time`. The token and pre-signed URLs are never logged."""

from __future__ import annotations

import logging
from dataclasses import dataclass
from typing import Any

import httpx
import structlog

from . import __version__
from .clock import Clock, SystemClock, parse_iso

log = structlog.get_logger(__name__)
logging.getLogger("httpx").setLevel(logging.WARNING)  # httpx INFO lines contain URLs

API_PREFIX = "/api/edge/v1"
RETRY_DELAYS = (0.5, 1.0, 2.0)
CLOCK_SKEW_WARN_MS = 5000
RETRYABLE_STATUS = frozenset({408, 429})


class ApiError(Exception):
    def __init__(
        self,
        status: int,
        code: str,
        message: str,
        details: dict[str, Any] | None = None,
    ) -> None:
        super().__init__(f"{status} {code}: {message}")
        self.status = status
        self.code = code
        self.message = message
        self.details = details or {}

    @property
    def retryable(self) -> bool:
        """Network errors (status 0), 5xx, 408 and 429 are worth retrying."""
        return self.status == 0 or self.status >= 500 or self.status in RETRYABLE_STATUS


class DeviceRejected(ApiError):
    """401 or 403 `device_not_activated`: the agent must stop with a clear message."""

    @property
    def human_reason(self) -> str:
        if self.status == 401:
            return "device token is invalid or revoked: run `hv-edge activate --code <CODE>`"
        reason = self.details.get("reason")
        if reason == "disabled":
            return "this device is disabled in the HallVision cabinet"
        if reason == "subscription":
            return "the organization has no active subscription"
        return "the device is not activated"


@dataclass(frozen=True)
class ConfigResponse:
    not_modified: bool
    etag: str | None
    body: dict[str, Any] | None


class ApiClient:
    def __init__(
        self,
        api_url: str,
        token: str | None = None,
        transport: httpx.BaseTransport | None = None,
        clock: Clock | None = None,
        timeout: float = 15.0,
        upload_transport: httpx.BaseTransport | None = None,
    ) -> None:
        self._clock = clock or SystemClock()
        self.token = token
        self.clock_skew_ms: int | None = None
        self._skew_alert = False
        headers = {"Accept": "application/json", "User-Agent": f"hv-edge/{__version__}"}
        self._http = httpx.Client(
            base_url=api_url.rstrip("/") + API_PREFIX,
            headers=headers,
            timeout=timeout,
            transport=transport,
        )
        # Uploads go to pre-signed S3 URLs: separate client, never with the device token.
        self._upload = httpx.Client(timeout=120.0, transport=upload_transport or transport)

    def close(self) -> None:
        self._http.close()
        self._upload.close()

    # --- core ------------------------------------------------------------------------------------
    def request(
        self,
        method: str,
        path: str,
        json: Any = None,
        headers: dict[str, str] | None = None,
        retries: int = 2,
        auth: bool = True,
    ) -> httpx.Response:
        """Returns 2xx/304 responses; raises DeviceRejected / ApiError otherwise."""
        hdrs = dict(headers or {})
        if auth:
            if not self.token:
                raise DeviceRejected(401, "unauthenticated", "device is not activated")
            hdrs["Authorization"] = f"Bearer {self.token}"
        attempt = 0
        while True:
            try:
                resp = self._send(method, path, json, hdrs)
                error = None if resp.status_code < 400 else self._error(resp)
            except httpx.TransportError as exc:
                resp = None
                error = ApiError(0, "network_error", type(exc).__name__)
            if error is None and resp is not None:
                return resp
            assert error is not None
            if isinstance(error, DeviceRejected) or not error.retryable or attempt >= retries:
                raise error
            delay = RETRY_DELAYS[min(attempt, len(RETRY_DELAYS) - 1)]
            if resp is not None and resp.status_code == 429:
                delay = max(delay, _retry_after(resp))
            attempt += 1
            log.info("api_retry", path=path, status=error.status, attempt=attempt)
            self._clock.sleep(delay)

    def _send(self, method: str, path: str, json: Any, headers: dict[str, str]) -> httpx.Response:
        sent = self._clock.time()
        resp = self._http.request(method, path, json=json, headers=headers)
        self._update_skew(resp, sent, self._clock.time())
        return resp

    def _update_skew(self, resp: httpx.Response, sent: float, received: float) -> None:
        header = resp.headers.get("X-Server-Time")
        if not header:
            return
        try:
            server = parse_iso(header)
        except ValueError:
            return
        skew = int(round((server - (sent + received) / 2.0) * 1000))
        self.clock_skew_ms = skew
        alert = abs(skew) > CLOCK_SKEW_WARN_MS
        if alert and not self._skew_alert:
            log.warning("clock_skew", clock_skew_ms=skew, hint="check NTP on the device")
        self._skew_alert = alert

    @property
    def clock_skew_alert(self) -> bool:
        return self._skew_alert

    @staticmethod
    def _error(resp: httpx.Response) -> ApiError:
        code, message = "http_error", resp.reason_phrase
        details: dict[str, Any] = {}
        try:
            body = resp.json()
            err = body.get("error") if isinstance(body, dict) else None
            if isinstance(err, dict):
                code = str(err.get("code") or code)
                message = str(err.get("message") or message)
                raw = err.get("details")
                details = raw if isinstance(raw, dict) else {}
        except ValueError:
            pass
        status = resp.status_code
        if status == 401 or (status == 403 and code == "device_not_activated"):
            return DeviceRejected(status, code, message, details)
        return ApiError(status, code, message, details)

    @staticmethod
    def _data(resp: httpx.Response) -> Any:
        body = resp.json()
        return body.get("data") if isinstance(body, dict) else None

    # --- endpoints -------------------------------------------------------------------------------
    def activate(self, code: str, hostname: str, capabilities: dict[str, Any]) -> dict[str, Any]:
        resp = self.request(
            "POST",
            "/activate",
            json={
                "activation_code": code,
                "hostname": hostname,
                "agent_version": __version__,
                "capabilities": capabilities,
            },
            auth=False,
            retries=1,
        )
        data = self._data(resp)
        assert isinstance(data, dict)
        return data

    def get_config(self, etag: str | None = None) -> ConfigResponse:
        headers = {"If-None-Match": etag} if etag else None
        resp = self.request("GET", "/config", headers=headers)
        if resp.status_code == 304:
            return ConfigResponse(True, etag, None)
        return ConfigResponse(False, resp.headers.get("ETag"), resp.json())

    def get_commands(self) -> list[dict[str, Any]]:
        data = self._data(self.request("GET", "/commands"))
        return list(data or [])

    def post_command_result(
        self, command_id: int, status: str, result: dict[str, Any] | None = None
    ) -> None:
        self.request(
            "POST",
            f"/commands/{command_id}/result",
            json={"status": status, "result": result or {}},
        )

    def post_observations(self, items: list[dict[str, Any]], retries: int = 0) -> dict[str, Any]:
        data = self._data(
            self.request("POST", "/observations", json={"items": items}, retries=retries)
        )
        return data if isinstance(data, dict) else {}

    def post_flow(self, items: list[dict[str, Any]], retries: int = 0) -> dict[str, Any]:
        data = self._data(self.request("POST", "/flow", json={"items": items}, retries=retries))
        return data if isinstance(data, dict) else {}

    def post_heartbeat(self, body: dict[str, Any]) -> dict[str, Any]:
        data = self._data(self.request("POST", "/heartbeat", json=body, retries=1))
        return data if isinstance(data, dict) else {}

    def create_snapshot(self, camera_id: int) -> dict[str, Any]:
        data = self._data(self.request("POST", "/snapshots", json={"camera_id": camera_id}))
        return data if isinstance(data, dict) else {}

    def complete_snapshot(self, camera_id: int) -> dict[str, Any]:
        data = self._data(
            self.request("POST", "/snapshots/complete", json={"camera_id": camera_id})
        )
        return data if isinstance(data, dict) else {}

    def create_clip(self, body: dict[str, Any]) -> dict[str, Any]:
        data = self._data(self.request("POST", "/clips", json=body))
        return data if isinstance(data, dict) else {}

    def complete_clip(self, clip_id: int) -> dict[str, Any]:
        data = self._data(self.request("POST", f"/clips/{clip_id}/complete"))
        return data if isinstance(data, dict) else {}

    def upload(
        self, url: str, content: bytes, headers: dict[str, str] | None = None, retries: int = 2
    ) -> None:
        """PUT to a pre-signed URL (no Authorization header; the URL itself is not logged)."""
        attempt = 0
        while True:
            try:
                resp = self._upload.put(url, content=content, headers=headers or {})
                if resp.status_code < 300:
                    return
                error = ApiError(resp.status_code, "upload_failed", "upload rejected by storage")
            except httpx.TransportError as exc:
                error = ApiError(0, "network_error", type(exc).__name__)
            if not error.retryable or attempt >= retries:
                raise error
            self._clock.sleep(RETRY_DELAYS[min(attempt, len(RETRY_DELAYS) - 1)])
            attempt += 1


def _retry_after(resp: httpx.Response) -> float:
    try:
        return min(float(resp.headers.get("Retry-After", "0")), 30.0)
    except ValueError:
        return 0.0
