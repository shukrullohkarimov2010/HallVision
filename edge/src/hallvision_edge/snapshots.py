"""Camera snapshots (docs/04-cv-edge.md section 9): JPEG 1280 px wide, quality 80, faces blurred
when the venue asks for it, uploaded via a pre-signed URL (`POST /snapshots` -> PUT -> complete)."""

from __future__ import annotations

from collections.abc import Callable

import cv2
import numpy as np

from .api_client import ApiClient, ApiError

MAX_WIDTH = 1280
QUALITY = 80
MAX_BYTES = 500 * 1024

Blurrer = Callable[[np.ndarray], np.ndarray]


def encode_jpeg(
    image: np.ndarray,
    max_width: int = MAX_WIDTH,
    quality: int = QUALITY,
    max_bytes: int = MAX_BYTES,
) -> bytes:
    """Scale to `max_width` and encode; lowers quality (then size) until it fits `max_bytes`."""
    h, w = image.shape[:2]
    if w > max_width:
        image = cv2.resize(image, (max_width, int(h * max_width / w)), interpolation=cv2.INTER_AREA)
    q = quality
    while True:
        ok, buf = cv2.imencode(".jpg", image, [cv2.IMWRITE_JPEG_QUALITY, q])
        if not ok:
            raise ValueError("JPEG encoding failed")
        if len(buf) <= max_bytes or (q <= 30 and image.shape[1] <= 320):
            return bytes(buf)
        if q > 30:
            q -= 10
        else:
            h2, w2 = image.shape[:2]
            image = cv2.resize(
                image, (int(w2 * 0.75), int(h2 * 0.75)), interpolation=cv2.INTER_AREA
            )


def upload_snapshot(
    api: ApiClient, camera_id: int, image: np.ndarray, blurrer: Blurrer | None = None
) -> int:
    """Returns the uploaded size in bytes. ApiError is propagated to the caller."""
    jpeg = encode_jpeg(blurrer(image) if blurrer is not None else image)
    target = api.create_snapshot(camera_id)
    url = target.get("upload_url")
    if not isinstance(url, str) or not url:
        raise ApiError(0, "invalid_response", "snapshot upload_url is missing")
    headers = {str(k): str(v) for k, v in (target.get("headers") or {}).items()}
    if not any(k.lower() == "content-type" for k in headers):
        headers["Content-Type"] = "image/jpeg"
    api.upload(url, jpeg, headers)
    api.complete_snapshot(camera_id)
    return len(jpeg)
