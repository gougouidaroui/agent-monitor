"""Agent configuration (TOML file) and enrolled identity (JSON file in the data dir)."""
from __future__ import annotations

import json
import os
import tomllib
from dataclasses import dataclass, asdict
from pathlib import Path


@dataclass
class Config:
    server_url: str = "http://127.0.0.1:8000"
    enrollment_token: str = ""
    data_dir: Path = Path("data")
    sample_interval: int = 10          # seconds between metric samples
    default_interval: int = 30         # check-in interval until the server says otherwise
    min_interval: int = 10             # hard limits on whatever interval the server asks for
    max_interval: int = 300
    batch_max_rows: int = 500
    batch_max_bytes: int = 256_000
    rollup_after_s: int = 3600         # raw rows older than this become hourly min/avg/max
    max_outbox_rows: int = 200_000
    max_outbox_age_days: int = 30
    ca_file: str = ""                  # private CA bundle used to verify the server ("" = system store)
    client_cert: str = ""              # mTLS client cert/key (optional override; normally managed on enroll)
    client_key: str = ""
    request_cert: str = "auto"         # auto (when https or ca_file set) | always | never
    cert_renew_days: int = 30          # renew client cert when fewer than this many days remain
    log_level: str = "INFO"

    @classmethod
    def load(cls, path: Path | None) -> "Config":
        cfg = cls()
        base = Path.cwd()
        if path is not None:
            path = Path(path).resolve()
            base = path.parent
            raw = tomllib.loads(path.read_text("utf-8-sig"))
            known = {f for f in cls.__dataclass_fields__}
            unknown = set(raw) - known
            if unknown:
                raise ValueError(f"unknown config keys: {sorted(unknown)}")
            for k, v in raw.items():
                setattr(cfg, k, v)
        # Environment overrides, handy for containers and tests
        for k in ("server_url", "enrollment_token", "ca_file", "request_cert"):
            env = os.environ.get(f"LANMON_{k.upper()}")
            if env:
                setattr(cfg, k, env)
        cfg.data_dir = (base / Path(cfg.data_dir)).resolve()
        for attr in ("ca_file", "client_cert", "client_key"):
            val = getattr(cfg, attr)
            if val:
                setattr(cfg, attr, str((base / Path(val)).resolve()))
        cfg.server_url = cfg.server_url.rstrip("/")
        return cfg

    def wants_cert(self) -> bool:
        mode = str(self.request_cert).lower()
        if mode == "always":
            return True
        if mode == "never":
            return False
        return self.server_url.startswith("https://") or bool(self.ca_file)


@dataclass
class Identity:
    agent_id: str
    agent_token: str
    server_url: str = ""
    cert_file: str = ""
    key_file: str = ""
    ca_file: str = ""
    cert_expires_at: str = ""

    @staticmethod
    def path(data_dir: Path) -> Path:
        return data_dir / "identity.json"

    @classmethod
    def load(cls, data_dir: Path) -> "Identity | None":
        p = cls.path(data_dir)
        if not p.exists():
            return None
        data = json.loads(p.read_text("utf-8"))
        known = set(cls.__dataclass_fields__)
        return cls(**{k: v for k, v in data.items() if k in known})

    def save(self, data_dir: Path) -> None:
        data_dir.mkdir(parents=True, exist_ok=True)
        p = self.path(data_dir)
        tmp = p.with_suffix(".tmp")
        fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        try:
            try:
                os.chmod(fd, 0o600)
            except OSError:
                pass  # Windows: rely on the data dir ACL set by the installer
            with os.fdopen(fd, "w", encoding="utf-8") as fh:
                fh.write(json.dumps(asdict(self), indent=2))
        except Exception:
            try:
                os.unlink(tmp)
            except OSError:
                pass
            raise
        os.replace(tmp, p)
