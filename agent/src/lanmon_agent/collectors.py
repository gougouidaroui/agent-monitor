"""Metric collection with psutil. Returns a flat dict of name -> float, so it's cheap to store and roll up."""
from __future__ import annotations

import os
import time

import psutil

_SKIP_FSTYPES = {"squashfs", "tmpfs", "devtmpfs", "overlay", "proc", "sysfs", "cgroup", "cgroup2", "autofs", ""}


def disk_mounts() -> list[str]:
    """One mountpoint per real device (the shortest path), so bind mounts/subvolumes aren't counted twice."""
    best: dict[str, str] = {}
    for part in psutil.disk_partitions(all=False):
        if part.fstype.lower() in _SKIP_FSTYPES or "loop" in part.device or part.mountpoint.startswith("/snap"):
            continue
        cur = best.get(part.device)
        if cur is None or len(part.mountpoint) < len(cur):
            best[part.device] = part.mountpoint
    return sorted(best.values())


class Collector:
    def __init__(self) -> None:
        psutil.cpu_percent(interval=None)  # prime: the first call always returns 0.0
        self._last_net = psutil.net_io_counters()
        self._last_t = time.monotonic()

    def collect(self) -> dict[str, float]:
        m: dict[str, float] = {}
        m["cpu"] = psutil.cpu_percent(interval=None)
        vm = psutil.virtual_memory()
        m["mem"] = vm.percent
        m["mem.used_mb"] = round(vm.used / 1_048_576, 1)
        m["swap"] = psutil.swap_memory().percent
        if hasattr(os, "getloadavg"):
            m["load1"] = round(os.getloadavg()[0], 2)

        for mount in disk_mounts():
            try:
                usage = psutil.disk_usage(mount)
            except (PermissionError, OSError):
                continue  # e.g. empty CD drive on Windows
            name = mount.rstrip("\\") or mount
            m[f"disk.{name}"] = usage.percent

        now = time.monotonic()
        net = psutil.net_io_counters()
        if net is not None:
            if self._last_net is not None:
                dt = max(now - self._last_t, 1e-6)
                m["net.rx_bps"] = round(max(net.bytes_recv - self._last_net.bytes_recv, 0) / dt, 1)
                m["net.tx_bps"] = round(max(net.bytes_sent - self._last_net.bytes_sent, 0) / dt, 1)
            self._last_net, self._last_t = net, now

        m["procs"] = float(len(psutil.pids()))
        m["uptime_s"] = round(time.time() - psutil.boot_time())
        return m
