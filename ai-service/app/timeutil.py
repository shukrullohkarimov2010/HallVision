from datetime import UTC, datetime


def iso_z(dt: datetime) -> str:
    """UTC ISO-8601 with a trailing Z, whole seconds."""
    return dt.astimezone(UTC).replace(microsecond=0).strftime("%Y-%m-%dT%H:%M:%SZ")
