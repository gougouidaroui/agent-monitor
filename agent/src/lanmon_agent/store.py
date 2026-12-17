"""Local SQLite outbox: samples, command results, seen commands, small key/value state.

All writes go through one connection guarded by a lock; WAL mode keeps it safe across power loss.
"""
from __future__ import annotations

import json
import sqlite3
import threading
from contextlib import contextmanager
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Iterator

SCHEMA = """
CREATE TABLE IF NOT EXISTS outbox (
    seq     INTEGER PRIMARY KEY,
    ts      TEXT NOT NULL,
    kind    TEXT NOT NULL,          -- 'raw' | 'hourly'
    payload TEXT NOT NULL           -- JSON object of metrics
);
CREATE INDEX IF NOT EXISTS outbox_ts ON outbox(ts);
CREATE TABLE IF NOT EXISTS results (
    command_id INTEGER PRIMARY KEY,
    payload    TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS seen_cmd (
    command_id INTEGER PRIMARY KEY,
    seen_at    TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS kv (
    k TEXT PRIMARY KEY,
    v TEXT
);
"""


def utcnow() -> datetime:
    return datetime.now(timezone.utc)


def iso(dt: datetime) -> str:
    return dt.astimezone(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def parse_iso(s: str) -> datetime:
    return datetime.fromisoformat(s.replace("Z", "+00:00"))


class Store:
    def __init__(self, path: Path | str):
        self.path = str(path)
        if self.path != ":memory:":
            Path(self.path).parent.mkdir(parents=True, exist_ok=True)
        self._lock = threading.RLock()
        self._inflight: set[int] = set()
        self._db = sqlite3.connect(self.path, check_same_thread=False, isolation_level=None)
        self._db.execute("PRAGMA journal_mode=WAL")
        self._db.execute("PRAGMA synchronous=NORMAL")
        self._db.execute("PRAGMA busy_timeout=5000")
        self._db.executescript(SCHEMA)

    def close(self) -> None:
        with self._lock:
            self._db.close()

    @contextmanager
    def _tx(self) -> Iterator[sqlite3.Connection]:
        with self._lock:
            self._db.execute("BEGIN IMMEDIATE")
            try:
                yield self._db
            except BaseException:
                self._db.execute("ROLLBACK")
                raise
            else:
                self._db.execute("COMMIT")

    # ---- key/value ---------------------------------------------------------------
    def get(self, key: str, default: str | None = None) -> str | None:
        with self._lock:
            row = self._db.execute("SELECT v FROM kv WHERE k=?", (key,)).fetchone()
        return row[0] if row else default

    def set(self, key: str, value: str) -> None:
        with self._tx() as db:
            db.execute("INSERT INTO kv(k, v) VALUES(?, ?) ON CONFLICT(k) DO UPDATE SET v=excluded.v", (key, value))

    @staticmethod
    def _take_seq(db: sqlite3.Connection) -> int:
        row = db.execute("SELECT v FROM kv WHERE k='next_seq'").fetchone()
        seq = int(row[0]) if row else 1
        db.execute(
            "INSERT INTO kv(k, v) VALUES('next_seq', ?) ON CONFLICT(k) DO UPDATE SET v=excluded.v", (str(seq + 1),)
        )
        return seq

    # ---- samples -----------------------------------------------------------------
    def add_sample(self, ts: datetime, metrics: dict, kind: str = "raw") -> int:
        with self._tx() as db:
            seq = self._take_seq(db)
            db.execute(
                "INSERT INTO outbox(seq, ts, kind, payload) VALUES(?, ?, ?, ?)",
                (seq, iso(ts), kind, json.dumps(metrics, separators=(",", ":"))),
            )
        return seq

    def next_batch(self, max_rows: int = 500, max_bytes: int = 256_000) -> list[dict]:
        """Oldest data first. Marks the rows in-flight so the rollup job leaves them alone."""
        out: list[dict] = []
        size = 0
        with self._lock:
            rows = self._db.execute(
                "SELECT seq, ts, kind, payload FROM outbox ORDER BY ts, seq LIMIT ?", (max_rows,)
            ).fetchall()
            for seq, ts, kind, payload in rows:
                size += len(payload) + 60
                if out and size > max_bytes:
                    break
                out.append({"seq": seq, "ts": ts, "kind": kind, "m": json.loads(payload)})
            self._inflight.update(s["seq"] for s in out)
        return out

    def release_inflight(self, seqs: list[int]) -> None:
        with self._lock:
            self._inflight.difference_update(seqs)

    def delete_samples(self, seqs: list[int]) -> None:
        if not seqs:
            return
        with self._tx() as db:
            db.executemany("DELETE FROM outbox WHERE seq=?", [(s,) for s in seqs])
            self._inflight.difference_update(seqs)

    def count(self) -> int:
        with self._lock:
            return self._db.execute("SELECT COUNT(*) FROM outbox").fetchone()[0]

    def rollup(self, now: datetime, older_than_s: int = 3600) -> int:
        """Collapse unsent raw rows from complete hours older than `older_than_s` into hourly rows.

        Each hourly row gets a fresh seq; the raw rows it replaces are deleted. Returns rows collapsed.
        """
        cutoff = (now - timedelta(seconds=older_than_s)).replace(minute=0, second=0, microsecond=0)
        with self._tx() as db:
            rows = db.execute(
                "SELECT seq, ts, payload FROM outbox WHERE kind='raw' AND ts < ? ORDER BY ts", (iso(cutoff),)
            ).fetchall()
            if not rows:
                return 0
            buckets: dict[str, list[tuple[int, dict]]] = {}
            inflight_hours: set[str] = set()
            for seq, ts, payload in rows:
                hour = ts[:13]
                if seq in self._inflight:
                    inflight_hours.add(hour)
                buckets.setdefault(hour, []).append((seq, json.loads(payload)))
            collapsed = 0
            for hour, items in buckets.items():
                if hour in inflight_hours:
                    continue
                agg: dict[str, list[float]] = {}
                for _, m in items:
                    for k, v in m.items():
                        if isinstance(v, (int, float)) and not isinstance(v, bool):
                            agg.setdefault(k, []).append(float(v))
                metrics: dict[str, object] = {k: [round(min(v), 3), round(sum(v) / len(v), 3), round(max(v), 3)] for k, v in agg.items()}
                metrics["_n"] = len(items)
                seq = self._take_seq(db)
                db.execute(
                    "INSERT INTO outbox(seq, ts, kind, payload) VALUES(?, ?, 'hourly', ?)",
                    (seq, f"{hour}:00:00Z", json.dumps(metrics, separators=(",", ":"))),
                )
                db.executemany("DELETE FROM outbox WHERE seq=?", [(s,) for s, _ in items])
                collapsed += len(items)
            return collapsed

    def enforce_cap(self, now: datetime, max_rows: int, max_age_days: int) -> int:
        """Drop the oldest rows beyond the size/age limits. The server will simply see a gap."""
        with self._tx() as db:
            before = db.execute("SELECT COUNT(*) FROM outbox").fetchone()[0]
            db.execute("DELETE FROM outbox WHERE ts < ?", (iso(now - timedelta(days=max_age_days)),))
            extra = db.execute("SELECT COUNT(*) FROM outbox").fetchone()[0] - max_rows
            if extra > 0:
                db.execute("DELETE FROM outbox WHERE seq IN (SELECT seq FROM outbox ORDER BY ts, seq LIMIT ?)", (extra,))
            return before - db.execute("SELECT COUNT(*) FROM outbox").fetchone()[0]

    # ---- command results ---------------------------------------------------------
    def add_result(self, command_id: int, result: dict) -> None:
        with self._tx() as db:
            db.execute(
                "INSERT OR IGNORE INTO results(command_id, payload) VALUES(?, ?)",
                (command_id, json.dumps(result, default=str)),
            )

    def pending_results(self, limit: int = 20) -> list[dict]:
        with self._lock:
            rows = self._db.execute("SELECT payload FROM results ORDER BY command_id LIMIT ?", (limit,)).fetchall()
        return [json.loads(r[0]) for r in rows]

    def delete_results(self, command_ids: list[int]) -> None:
        if command_ids:
            with self._tx() as db:
                db.executemany("DELETE FROM results WHERE command_id=?", [(c,) for c in command_ids])

    def mark_seen(self, command_id: int, now: datetime | None = None) -> bool:
        """True the first time a command id is seen, False afterwards (makes delivery idempotent)."""
        with self._tx() as db:
            cur = db.execute(
                "INSERT OR IGNORE INTO seen_cmd(command_id, seen_at) VALUES(?, ?)", (command_id, iso(now or utcnow()))
            )
            return cur.rowcount == 1

    def prune_seen(self, now: datetime, days: int = 7) -> None:
        with self._tx() as db:
            db.execute("DELETE FROM seen_cmd WHERE seen_at < ?", (iso(now - timedelta(days=days)),))
