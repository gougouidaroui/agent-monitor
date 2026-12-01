"""Sampler thread: collect metrics on a fixed cadence, write them to the outbox, run rollup/cap housekeeping."""
from __future__ import annotations

import logging
import threading
import time
from typing import Callable

from .collectors import Collector
from .store import Store, utcnow

log = logging.getLogger(__name__)


class Sampler:
    def __init__(self, store: Store, collector: Collector | None = None, *, interval: Callable[[], float] = lambda: 10,
                 rollup_after_s: int = 3600, max_rows: int = 200_000, max_age_days: int = 30,
                 housekeeping_every_s: int = 600):
        self.store = store
        self.collector = collector or Collector()
        self.interval = interval
        self.rollup_after_s = rollup_after_s
        self.max_rows, self.max_age_days = max_rows, max_age_days
        self.housekeeping_every_s = housekeeping_every_s
        self._last_hk = 0.0

    def sample_once(self) -> int:
        return self.store.add_sample(utcnow(), self.collector.collect())

    def housekeeping(self) -> None:
        now = utcnow()
        n = self.store.rollup(now, self.rollup_after_s)
        if n:
            log.info("rolled up %d raw samples into hourly aggregates", n)
        dropped = self.store.enforce_cap(now, self.max_rows, self.max_age_days)
        if dropped:
            log.warning("outbox over limits: dropped %d oldest rows", dropped)
        self.store.prune_seen(now)

    def run(self, stop: threading.Event) -> None:
        next_t = time.monotonic()
        while not stop.is_set():
            try:
                self.sample_once()
                if time.monotonic() - self._last_hk >= self.housekeeping_every_s:
                    self._last_hk = time.monotonic()
                    self.housekeeping()
            except Exception:  # noqa: BLE001
                log.exception("sampling failed")
            # fixed cadence (no drift), and skip missed ticks instead of bursting
            next_t += max(float(self.interval()), 1.0)
            now = time.monotonic()
            if next_t < now:
                next_t = now
            stop.wait(next_t - now)
