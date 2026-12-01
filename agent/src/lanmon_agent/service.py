"""Wiring: enrollment, logging, and the long-running agent process (sampler + check-in threads)."""
from __future__ import annotations

import logging
import logging.handlers
import platform
import random
import signal
import socket
import sys
import threading
import uuid
from pathlib import Path

from . import __version__
from .checkin import CheckinLoop
from .commands import CommandExecutor
from .config import Config, Identity
from .pki import cert_expires_at, generate_key_and_csr, needs_renewal, write_secret_file
from .sampler import Sampler
from .store import Store, iso
from .transport import Transport, TransportError

log = logging.getLogger("lanmon_agent")


def setup_logging(cfg: Config, to_console: bool = True) -> None:
    logs = cfg.data_dir / "logs"
    logs.mkdir(parents=True, exist_ok=True)
    root = logging.getLogger()
    root.setLevel(cfg.log_level.upper())
    for h in list(root.handlers):
        if getattr(h, "_lanmon", False):
            root.removeHandler(h)
            h.close()
    fmt = logging.Formatter("%(asctime)s %(levelname)-7s %(name)s: %(message)s")
    fh = logging.handlers.RotatingFileHandler(logs / "agent.log", maxBytes=5_000_000, backupCount=3, encoding="utf-8")
    fh.setFormatter(fmt)
    fh._lanmon = True  # type: ignore[attr-defined]
    root.addHandler(fh)
    if to_console:
        sh = logging.StreamHandler()
        sh.setFormatter(fmt)
        sh._lanmon = True  # type: ignore[attr-defined]
        root.addHandler(sh)
    logging.getLogger("urllib3").setLevel(logging.WARNING)


def check_config(cfg: Config) -> list[str]:
    """Validate config and data directory permissions before starting as a service. Returns error messages."""
    errors: list[str] = []
    if not cfg.server_url.startswith(("http://", "https://")):
        errors.append(f"invalid server_url: {cfg.server_url!r}")
    if cfg.ca_file and not Path(cfg.ca_file).is_file():
        errors.append(f"ca_file not found: {cfg.ca_file}")
    if cfg.client_cert and not Path(cfg.client_cert).is_file():
        errors.append(f"client_cert not found: {cfg.client_cert}")
    if cfg.client_key and not Path(cfg.client_key).is_file():
        errors.append(f"client_key not found: {cfg.client_key}")
    if cfg.min_interval < 1 or cfg.max_interval < cfg.min_interval:
        errors.append(f"invalid interval bounds: min={cfg.min_interval}, max={cfg.max_interval}")
    try:
        cfg.data_dir.mkdir(parents=True, exist_ok=True)
        probe = cfg.data_dir / ".write_probe"
        probe.write_text("ok", "utf-8")
        probe.unlink()
    except OSError as e:
        errors.append(f"data_dir not writable ({cfg.data_dir}): {e}")
    if Identity.load(cfg.data_dir) is None and not cfg.enrollment_token:
        errors.append("not enrolled yet and enrollment_token is empty")
    return errors


def machine_id() -> str:
    """Stable per-machine id, so re-enrolling the same box can be recognized server-side."""
    for p in ("/etc/machine-id", "/var/lib/dbus/machine-id"):
        try:
            v = Path(p).read_text().strip()
            if v:
                return v
        except OSError:
            pass
    if sys.platform == "win32":
        try:
            import winreg
            with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, r"SOFTWARE\Microsoft\Cryptography") as k:
                return str(winreg.QueryValueEx(k, "MachineGuid")[0])
        except OSError:
            pass
    return f"node-{uuid.getnode():012x}"


def make_transport(cfg: Config, identity: Identity | None = None) -> Transport:
    ca_file = cfg.ca_file or (identity.ca_file if identity else "")
    client_cert = cfg.client_cert or (identity.cert_file if identity else "")
    client_key = cfg.client_key or (identity.key_file if identity else "")
    token = identity.agent_token if identity else ""
    return Transport(cfg.server_url, token=token, ca_file=ca_file, client_cert=client_cert, client_key=client_key)


def _save_cert_material(cfg: Config, ident: Identity, cert_pem: str, key_pem: str, ca_pem: str = "") -> None:
    certs_dir = cfg.data_dir / "certs"
    ident.key_file = write_secret_file(certs_dir / "client.key", key_pem, 0o600)
    ident.cert_file = write_secret_file(certs_dir / "client.crt", cert_pem, 0o644)
    if ca_pem:
        ident.ca_file = write_secret_file(certs_dir / "ca.crt", ca_pem, 0o644)
    ident.cert_expires_at = iso(cert_expires_at(cert_pem))


def enroll(cfg: Config) -> Identity:
    if not cfg.enrollment_token:
        raise RuntimeError("no enrollment_token configured; get one from the server (php artisan lanmon:enrollment-token)")
    mid = machine_id()
    body = {
        "enrollment_token": cfg.enrollment_token,
        "hostname": socket.gethostname(),
        "machine_id": mid,
        "os": platform.system(),
        "os_version": f"{platform.release()} {platform.version()}"[:190],
        "arch": platform.machine(),
        "agent_version": __version__,
    }
    key_pem = ""
    if cfg.wants_cert():
        key_pem, csr_pem = generate_key_and_csr(mid)
        body["csr"] = csr_pem

    reply = make_transport(cfg).post("/api/v1/enroll", body)
    if reply.status not in (200, 201):
        raise RuntimeError(f"enrollment failed: HTTP {reply.status} {reply.data}")

    ident = Identity(agent_id=reply.data["agent_id"], agent_token=reply.data["agent_token"], server_url=cfg.server_url)
    if reply.data.get("client_cert") and key_pem:
        _save_cert_material(cfg, ident, reply.data["client_cert"], key_pem, reply.data.get("ca_cert", ""))
        log.info("saved mTLS client certificate (expires %s)", ident.cert_expires_at)
    ident.save(cfg.data_dir)
    log.info("enrolled as agent %s", ident.agent_id)
    return ident


def maybe_renew_cert(cfg: Config, ident: Identity, transport: Transport) -> bool:
    if not ident.cert_file or not needs_renewal(ident.cert_expires_at, cfg.cert_renew_days):
        return False
    key_pem, csr_pem = generate_key_and_csr(ident.agent_id)
    try:
        reply = transport.post("/api/v1/cert/renew", {"csr": csr_pem})
    except TransportError as e:
        log.warning("certificate renewal failed (%s); will retry later", e)
        return False
    if reply.status != 200 or not reply.data.get("client_cert"):
        log.warning("certificate renewal rejected: HTTP %s %s", reply.status, reply.data)
        return False
    _save_cert_material(cfg, ident, reply.data["client_cert"], key_pem, reply.data.get("ca_cert", ""))
    ident.save(cfg.data_dir)
    transport.set_tls(ca_file=cfg.ca_file or ident.ca_file, client_cert=ident.cert_file, client_key=ident.key_file)
    log.info("renewed mTLS client certificate (expires %s)", ident.cert_expires_at)
    return True


class Agent:
    def __init__(self, cfg: Config):
        self.cfg = cfg
        self.stop = threading.Event()
        self.store = Store(cfg.data_dir / "agent.db")
        self.identity: Identity | None = Identity.load(cfg.data_dir)

    def _sample_interval(self) -> float:
        return float(self.store.get("sample_interval") or self.cfg.sample_interval)

    def _apply_config(self, conf: dict) -> None:
        if "sample_interval" in conf:
            v = max(1, min(int(conf["sample_interval"]), 3600))
            self.store.set("sample_interval", str(v))
            log.info("server set sample interval to %ss", v)

    def _ensure_enrolled(self) -> bool:
        """Retry enrollment with backoff while still collecting samples."""
        attempt = 0
        rng = random.Random()
        while self.identity is None and not self.stop.is_set():
            try:
                self.identity = enroll(self.cfg)
            except (TransportError, RuntimeError) as e:
                attempt += 1
                delay = rng.uniform(0, min(300, 10 * 2 ** attempt))
                log.warning("enrollment failed (%s); retry in %.0fs", e, delay)
                self.stop.wait(delay)
        return self.identity is not None

    def run(self) -> None:
        log.info("lanmon-agent %s starting (data dir %s)", __version__, self.cfg.data_dir)
        for sig in (signal.SIGINT, signal.SIGTERM):
            try:
                signal.signal(sig, lambda *_: self.stop.set())
            except (ValueError, OSError):
                pass  # not in the main thread (e.g. Windows service host)

        sampler = Sampler(self.store, interval=self._sample_interval, rollup_after_s=self.cfg.rollup_after_s,
                          max_rows=self.cfg.max_outbox_rows, max_age_days=self.cfg.max_outbox_age_days)
        t_sample = threading.Thread(target=sampler.run, args=(self.stop,), name="sampler", daemon=True)
        t_sample.start()  # data is collected even before enrollment succeeds

        executor = CommandExecutor(self.store)
        try:
            if not self._ensure_enrolled():
                return
            assert self.identity is not None
            transport = make_transport(self.cfg, self.identity)
            loop = CheckinLoop(
                self.store, transport, executor, self.identity.agent_id,
                default_interval=self.cfg.default_interval, min_interval=self.cfg.min_interval,
                max_interval=self.cfg.max_interval, batch_max_rows=self.cfg.batch_max_rows,
                batch_max_bytes=self.cfg.batch_max_bytes, on_config=self._apply_config,
                on_before_checkin=lambda: maybe_renew_cert(self.cfg, self.identity, transport),
            )
            loop.run(self.stop)
        finally:
            self.stop.set()
            executor.shutdown()
            t_sample.join(timeout=5)
            self.store.close()
            log.info("lanmon-agent stopped")
