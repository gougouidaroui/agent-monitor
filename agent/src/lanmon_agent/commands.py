"""On-demand commands. Only allowlisted handlers can run, and arbitrary shell is not supported, by design."""
from __future__ import annotations

import json
import logging
import platform
import shutil
import socket
import subprocess
import sys
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
from typing import Callable

import psutil

from . import __version__
from .store import Store, iso, parse_iso, utcnow

log = logging.getLogger(__name__)


# ---- handlers ------------------------------------------------------------------------
def h_ping(args: dict) -> dict:
    return {"pong": True}


def h_system_info(args: dict) -> dict:
    vm = psutil.virtual_memory()
    return {
        "hostname": socket.gethostname(),
        "os": platform.system(),
        "os_release": platform.release(),
        "os_version": platform.version(),
        "arch": platform.machine(),
        "cpu_count": psutil.cpu_count(logical=True),
        "cpu_physical": psutil.cpu_count(logical=False),
        "mem_total_mb": round(vm.total / 1_048_576),
        "boot_time": iso(datetime.fromtimestamp(psutil.boot_time(), timezone.utc)),
        "python": sys.version.split()[0],
        "agent_version": __version__,
    }


def h_list_processes(args: dict) -> dict:
    top = max(1, min(int(args.get("top", 20)), 200))
    sort = args.get("sort", "cpu")
    procs = list(psutil.process_iter(["pid", "name", "username"]))
    for p in procs:  # prime cpu_percent, then measure over a short window
        try:
            p.cpu_percent(None)
        except psutil.Error:
            pass
    time.sleep(0.5)
    rows = []
    for p in procs:
        try:
            with p.oneshot():
                rows.append({
                    "pid": p.pid,
                    "name": p.info["name"],
                    "user": p.info["username"],
                    "cpu": round(p.cpu_percent(None), 1),
                    "mem_mb": round(p.memory_info().rss / 1_048_576, 1),
                })
        except psutil.Error:
            continue
    key = "mem_mb" if sort == "mem" else "cpu"
    rows.sort(key=lambda r: r[key], reverse=True)
    return {"processes": rows[:top], "total": len(rows)}


def h_disk_usage(args: dict) -> dict:
    out = []
    for part in psutil.disk_partitions(all=False):
        try:
            u = psutil.disk_usage(part.mountpoint)
        except OSError:
            continue
        out.append({"device": part.device, "mount": part.mountpoint, "fstype": part.fstype,
                    "total_gb": round(u.total / 1e9, 2), "used_gb": round(u.used / 1e9, 2), "percent": u.percent})
    return {"disks": out}


def h_network_interfaces(args: dict) -> dict:
    stats = psutil.net_if_stats()
    out = []
    for name, addrs in psutil.net_if_addrs().items():
        st = stats.get(name)
        out.append({
            "name": name,
            "up": bool(st and st.isup),
            "speed_mbps": st.speed if st else None,
            "addresses": [{"family": str(a.family.name if hasattr(a.family, "name") else a.family), "address": a.address}
                          for a in addrs],
        })
    return {"interfaces": out}


def h_list_services(args: dict) -> dict:
    if sys.platform == "win32":
        rows = []
        for s in psutil.win_service_iter():  # type: ignore[attr-defined]
            try:
                d = s.as_dict()
                rows.append({"name": d["name"], "display": d["display_name"], "status": d["status"], "start": d["start_type"]})
            except psutil.Error:
                continue
        return {"services": rows}
    if shutil.which("systemctl"):
        cp = subprocess.run(
            ["systemctl", "list-units", "--type=service", "--all", "--no-pager", "--output=json"],
            capture_output=True, text=True, timeout=20, check=False,
        )
        if cp.returncode == 0 and cp.stdout.strip().startswith("["):
            units = json.loads(cp.stdout)
            return {"services": [{"name": u.get("unit"), "load": u.get("load"), "active": u.get("active"),
                                  "sub": u.get("sub"), "description": u.get("description")} for u in units]}
        raise RuntimeError(f"systemctl failed: {cp.stderr.strip()[:200]}")
    raise RuntimeError("no supported service manager found")


HANDLERS: dict[str, Callable[[dict], dict]] = {
    "ping": h_ping,
    "system_info": h_system_info,
    "list_processes": h_list_processes,
    "list_services": h_list_services,
    "disk_usage": h_disk_usage,
    "network_interfaces": h_network_interfaces,
}


# ---- executor ------------------------------------------------------------------------
class CommandExecutor:
    """Runs commands in a small pool. Results (ok/error/timeout/expired/unknown) are written to the store."""

    def __init__(self, store: Store, workers: int = 2, handlers: dict | None = None, now=utcnow):
        self.store = store
        self.handlers = handlers if handlers is not None else HANDLERS
        self.now = now
        self._pool = ThreadPoolExecutor(max_workers=workers, thread_name_prefix="cmd")
        self._final: dict[int, None] = {}
        self._final_max = 500
        self._timers: set[threading.Timer] = set()
        self._lock = threading.Lock()

    def _finish(self, cmd_id: int, status: str, data=None, error: str | None = None) -> None:
        with self._lock:
            if cmd_id in self._final:
                return  # e.g. finished after we already reported a timeout
            if len(self._final) >= self._final_max:
                self._final.pop(next(iter(self._final)))
            self._final[cmd_id] = None
        res = {"command_id": cmd_id, "status": status, "finished_at": iso(self.now())}
        if data is not None:
            res["data"] = data
        if error:
            res["error"] = error[:2000]
        self.store.add_result(cmd_id, res)
        log.info("command %s finished: %s", cmd_id, status)

    def submit(self, cmd: dict) -> None:
        cmd_id = int(cmd["id"])
        ctype = cmd.get("type", "")
        exp = cmd.get("expires_at")
        if exp and parse_iso(exp) < self.now():
            return self._finish(cmd_id, "expired")
        handler = self.handlers.get(ctype)
        if handler is None:
            return self._finish(cmd_id, "unknown", error=f"unsupported command type: {ctype!r}")

        timeout = float(cmd.get("timeout") or 30)
        timer = threading.Timer(timeout, self._finish, args=(cmd_id, "timeout"), kwargs={"error": f"exceeded {timeout}s"})
        timer.daemon = True
        with self._lock:
            self._timers.add(timer)

        def run():
            try:
                data = handler(cmd.get("args") or {})
                self._finish(cmd_id, "ok", data=data)
            except Exception as e:  # noqa: BLE001 - every failure has to be reported back
                self._finish(cmd_id, "error", error=f"{type(e).__name__}: {e}")
            finally:
                timer.cancel()
                with self._lock:
                    self._timers.discard(timer)

        timer.start()
        self._pool.submit(run)

    def shutdown(self) -> None:
        with self._lock:
            timers = list(self._timers)
            self._timers.clear()
        for t in timers:
            t.cancel()
        self._pool.shutdown(wait=True, cancel_futures=True)
