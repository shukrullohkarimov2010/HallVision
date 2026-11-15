import hmac

from fastapi import Depends, Header, HTTPException, status

from .config import Settings, get_settings


def require_internal_key(
    x_internal_key: str | None = Header(default=None),
    settings: Settings = Depends(get_settings),
) -> None:
    """Only the backend may call this service: constant-time compare of X-Internal-Key."""
    expected = settings.ai_service_key
    if not expected or not x_internal_key or not hmac.compare_digest(x_internal_key, expected):
        raise HTTPException(status_code=status.HTTP_401_UNAUTHORIZED, detail="invalid internal key")
