"""The check-in loop: drain the outbox, deliver command results, receive commands and pacing from the server."""
from __future__ import annotations

import logging
import random
import threading
import uuid
from datetime import datetime
from typing import Callable

from . import __version__
from .commands import CommandExecutor
from .store import Store, iso, parse_iso, utcnow
from .transport import Transport, TransportError

log = logging.getLogger(__name__)

BOOT_ID = str(uuid.uuid4())  # changes on every process start, so the server can detect restarts


class CheckinLoop:
    def __init__(
        self,
        store: Store,
        transport: Transport,
        executor: CommandExecutor,
        agent_id: str,
        *,
        default_interval: int = 30,
        min_interval: int = 10,
        max_interval: int = 300,
        batch_max_rows: int = 500,
        batch_max_bytes: int = 256_000,
        backoff_base: float = 10.0,
        backoff_cap: float = 300.0,
        on_config: Callable[[dict], None] | None = None,
        on_unauthorized: Callable[[], None] | None = None,
        on_before_checkin: Callable[[], None] | None = None,
        rng: random.Random | None = None,
        now: Callable[[], datetime] = utcnow,
    ):
        self.store, self.transport, self.executor = store, transport, executor
        self.agent_id = agent_id
        self.min_interval, self.max_interval = min_interval, max_interval
        self.interval = self._clamp(int(store.get("interval") or default_interval))
        self.batch_max_rows, self.batch_max_bytes = batch_max_rows, batch_max_bytes
        self.backoff_base, self.backoff_cap = backoff_base, backoff_cap
        self.on_config = on_config
        self.on_unauthorized = on_unauthorized
        self.on_before_checkin = on_before_checkin
        self.rng = rng or random.Random()
        self.now = now
        self.failures = 0
        self.clock_skew_s = 0.0

    def _clamp(self, v: float) -> int:
        return int(min(max(v, self.min_interval), self.max_interval))

    def _backoff(self) -> float:
        return self.rng.uniform(0, min(self.backoff_cap, self.backoff_base * (2 ** min(self.failures, 20))))

    def _jittered(self) -> float:
        return self.interval * self.rng.uniform(0.8, 1.2)

    def run_once(self) -> float:
        """One check-in. Returns how long to sleep before the next one."""
        if self.on_before_checkin:
            try:
                self.on_before_checkin()
            except Exception:  # noqa: BLE001 - renewal failure must not block check-ins while current cert works
                log.exception("pre-checkin hook failed")
        batch = self.store.next_batch(self.batch_max_rows, self.batch_max_bytes)
        seqs = [s["seq"] for s in batch]
        results = self.store.pending_results()
        body = {
            "agent_id": self.agent_id,
            "boot_id": BOOT_ID,
            "agent_version": __version__,
            "sent_at": iso(self.now()),
            "interval": self.interval,
            "backlog": self.store.count(),
            "config_version": int(self.store.get("config_version") or 0),
            "samples": batch,
            "results": results,
        }
        committed = False
        try:
            try:
                reply = self.transport.post("/api/v1/checkin", body)
            except TransportError as e:
                self.failures += 1
                delay = self._backoff()
                log.warning("check-in failed (%s); retry in %.0fs", e, delay)
                return delay

            if reply.status in (401, 403):
                self.failures += 1
                log.error("server rejected agent credentials (HTTP %s); still collecting, not sending", reply.status)
                if self.on_unauthorized:
                    self.on_unauthorized()
                return float(self.max_interval)

            if reply.status != 200:
                self.failures += 1
                ra = reply.retry_after
                delay = min(max(ra, 1.0), self.backoff_cap) if ra is not None else self._backoff()
                log.warning("check-in HTTP %s %s; retry in %.0fs", reply.status, str(reply.data)[:200], delay)
                return delay

            # 200: delete committed samples before releasing inflight so rollup cannot re-aggregate them
            self.store.delete_samples(seqs)
            self.store.delete_results([int(r["command_id"]) for r in results])
            committed = True
        finally:
            if not committed:
                self.store.release_inflight(seqs)

        self.failures = 0
        data = reply.data

        if data.get("server_time"):
            try:
                self.clock_skew_s = (parse_iso(data["server_time"]) - self.now()).total_seconds()
                if abs(self.clock_skew_s) > 60:
                    log.warning("clock skew vs server is %.0fs; timestamps may be off", self.clock_skew_s)
            except ValueError:
                pass

        cv = data.get("config_version")
        if cv is not None and int(cv) != int(self.store.get("config_version") or 0) and data.get("config") is not None:
            if self.on_config:
                self.on_config(data["config"])
            self.store.set("config_version", str(int(cv)))

        for cmd in data.get("commands") or []:
            if self.store.mark_seen(int(cmd["id"]), self.now()):
                log.info("received command %s (%s)", cmd["id"], cmd.get("type"))
                self.executor.submit(cmd)

        if data.get("next_interval") is not None:
            new = self._clamp(float(data["next_interval"]))
            if new != self.interval:
                log.info("server set check-in interval to %ss", new)
                self.interval = new
                self.store.set("interval", str(new))

        log.debug("check-in ok: sent %d samples, %d results", len(batch), len(results))
        return self._jittered()

    def run(self, stop: threading.Event) -> None:
        # Random start offset so a whole LAN coming back at once doesn't hit the server together
        delay = self.rng.uniform(0, self.interval)
        while not stop.wait(delay):
            try:
                delay = self.run_once()
            except Exception:  # noqa: BLE001 - the loop must never die
                log.exception("unexpected error in check-in loop")
                self.failures += 1
                delay = self._backoff()
