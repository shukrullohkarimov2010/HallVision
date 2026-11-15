"""SQLite outbox for observations and flow (docs/04-cv-edge.md section 10), 72 h offline."""

from __future__ import annotations

import json
import random
import sqlite3
import threading
from collections.abc import Iterable, Sequence
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import structlog

from .clock import Clock, SystemClock

log = structlog.get_logger(__name__)

TTL_SEC = 72 * 3600
MAX_DB_BYTES = 500 * 1024 * 1024
BATCH_LIMIT = 200
BACKOFF_CAP_SEC = 60.0
JITTER = 0.2

_SCHEMA = """
CREATE TABLE IF NOT EXISTS outbox (
    id INTEGER PRIMARY KEY,
    uuid TEXT UNIQUE,
    kind TEXT,
    payload TEXT,
    created_at REAL,
    attempts INTEGER DEFAULT 0,
    next_try_at REAL
);
CREATE INDEX IF NOT EXISTS outbox_kind_due ON outbox (kind, next_try_at, created_at);
CREATE TABLE IF NOT EXISTS dead_letter (
    id INTEGER PRIMARY KEY,
    uuid TEXT,
    kind TEXT,
    payload TEXT,
    created_at REAL,
    attempts INTEGER,
    failed_at REAL,
    reason TEXT
);
"""


@dataclass(frozen=True)
class OutboxItem:
    id: int
    uuid: str
    kind: str
    payload: dict[str, Any]
    created_at: float
    attempts: int


class Outbox:
    def __init__(
        self,
        path: Path | str,
        clock: Clock | None = None,
        ttl_sec: float = TTL_SEC,
        max_bytes: int = MAX_DB_BYTES,
        rng: random.Random | None = None,
    ) -> None:
        self.path = str(path)
        if self.path != ":memory:":
            Path(self.path).parent.mkdir(parents=True, exist_ok=True)
        self._clock = clock or SystemClock()
        self.ttl_sec = ttl_sec
        self.max_bytes = max_bytes
        self._rng = rng or random.Random()
        self._lock = threading.Lock()
        self._db = sqlite3.connect(self.path, check_same_thread=False, isolation_level=None)
        self._db.execute("PRAGMA journal_mode=WAL")
        self._db.execute("PRAGMA synchronous=NORMAL")
        self._db.executescript(_SCHEMA)

    def close(self) -> None:
        with self._lock:
            self._db.close()

    # --- writing ---------------------------------------------------------------------------------
    def put(self, kind: str, payload: dict[str, Any], uuid: str | None = None) -> bool:
        """Enqueue; an existing uuid is ignored (idempotent). Returns True when inserted."""
        key = uuid or str(payload.get("uuid") or "")
        if not key:
            raise ValueError("outbox items need a uuid")
        now = self._clock.time()
        with self._lock:
            cur = self._db.execute(
                "INSERT OR IGNORE INTO outbox (uuid, kind, payload, created_at, attempts, "
                "next_try_at) VALUES (?, ?, ?, ?, 0, ?)",
                (key, kind, json.dumps(payload, separators=(",", ":")), now, now),
            )
            return cur.rowcount == 1

    def put_many(self, kind: str, payloads: Iterable[dict[str, Any]]) -> int:
        return sum(self.put(kind, p) for p in payloads)

    # --- reading ---------------------------------------------------------------------------------
    def due(
        self, kind: str, limit: int = BATCH_LIMIT, now: float | None = None
    ) -> list[OutboxItem]:
        """Oldest first (created_at), only items whose next_try_at has come."""
        now = self._clock.time() if now is None else now
        with self._lock:
            rows = self._db.execute(
                "SELECT id, uuid, kind, payload, created_at, attempts FROM outbox "
                "WHERE kind = ? AND next_try_at <= ? ORDER BY created_at, id LIMIT ?",
                (kind, now, limit),
            ).fetchall()
        return [OutboxItem(r[0], r[1], r[2], json.loads(r[3]), r[4], r[5]) for r in rows]

    def size(self, kind: str | None = None) -> int:
        with self._lock:
            if kind is None:
                row = self._db.execute("SELECT COUNT(*) FROM outbox").fetchone()
            else:
                row = self._db.execute(
                    "SELECT COUNT(*) FROM outbox WHERE kind = ?", (kind,)
                ).fetchone()
        return int(row[0])

    def dead_letters(self) -> list[dict[str, Any]]:
        with self._lock:
            rows = self._db.execute(
                "SELECT uuid, kind, payload, attempts, reason FROM dead_letter ORDER BY id"
            ).fetchall()
        return [
            {
                "uuid": r[0],
                "kind": r[1],
                "payload": json.loads(r[2]),
                "attempts": r[3],
                "reason": r[4],
            }
            for r in rows
        ]

    # --- results ---------------------------------------------------------------------------------
    def ack(self, ids: Sequence[int]) -> None:
        if not ids:
            return
        with self._lock:
            self._db.executemany("DELETE FROM outbox WHERE id = ?", [(i,) for i in ids])

    def retry(self, ids: Sequence[int], now: float | None = None) -> None:
        """Network error / 5xx / 408 / 429: attempts++, next try in min(2^attempts, 60) s +-20%."""
        now = self._clock.time() if now is None else now
        with self._lock:
            for item_id in ids:
                row = self._db.execute(
                    "SELECT attempts FROM outbox WHERE id = ?", (item_id,)
                ).fetchone()
                if row is None:
                    continue
                attempts = int(row[0]) + 1
                delay = min(2.0**attempts, BACKOFF_CAP_SEC)
                delay *= 1.0 + self._rng.uniform(-JITTER, JITTER)
                self._db.execute(
                    "UPDATE outbox SET attempts = ?, next_try_at = ? WHERE id = ?",
                    (attempts, now + delay, item_id),
                )

    def dead_letter(self, ids: Sequence[int], reason: str, now: float | None = None) -> None:
        """Permanent rejection (4xx other than 408/429, item rejected by the server)."""
        if not ids:
            return
        now = self._clock.time() if now is None else now
        with self._lock:
            self._db.execute("BEGIN")
            for item_id in ids:
                self._db.execute(
                    "INSERT INTO dead_letter (uuid, kind, payload, created_at, attempts, "
                    "failed_at, reason) SELECT uuid, kind, payload, created_at, attempts, ?, ? "
                    "FROM outbox WHERE id = ?",
                    (now, reason, item_id),
                )
                self._db.execute("DELETE FROM outbox WHERE id = ?", (item_id,))
            self._db.execute("COMMIT")
        log.warning("outbox_dead_letter", count=len(ids), reason=reason)

    # --- housekeeping ----------------------------------------------------------------------------
    def purge_expired(self, now: float | None = None) -> int:
        """Records older than the TTL (72 h) are dropped: the server rejects them anyway."""
        now = self._clock.time() if now is None else now
        with self._lock:
            cur = self._db.execute("DELETE FROM outbox WHERE created_at < ?", (now - self.ttl_sec,))
            removed = cur.rowcount
        if removed:
            log.warning("outbox_expired", count=removed)
        return removed

    def used_bytes(self) -> int:
        with self._lock:
            page_size = self._db.execute("PRAGMA page_size").fetchone()[0]
            pages = self._db.execute("PRAGMA page_count").fetchone()[0]
            free = self._db.execute("PRAGMA freelist_count").fetchone()[0]
        return int((pages - free) * page_size)

    def enforce_size_limit(self, chunk: int = 500) -> int:
        """Above `max_bytes` the oldest observations are deleted; flow is kept."""
        removed = 0
        while self.used_bytes() > self.max_bytes:
            with self._lock:
                cur = self._db.execute(
                    "DELETE FROM outbox WHERE id IN (SELECT id FROM outbox WHERE kind = "
                    "'observations' ORDER BY created_at, id LIMIT ?)",
                    (chunk,),
                )
                count = cur.rowcount
            if count <= 0:
                break
            removed += count
        if removed:
            log.warning("outbox_size_limit", removed=removed)
        return removed
