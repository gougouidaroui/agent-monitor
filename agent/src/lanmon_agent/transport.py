"""HTTP transport: JSON + gzip over HTTPS, optional private CA and client certificate."""
from __future__ import annotations

import gzip
import json
import math
from dataclasses import dataclass

import requests

from . import USER_AGENT


class TransportError(Exception):
    """Network-level failure (DNS, refused, TLS, timeout). The caller should back off and retry."""


@dataclass
class Reply:
    status: int
    data: dict
    retry_after: float | None = None


class Transport:
    def __init__(self, base_url: str, token: str = "", ca_file: str = "", client_cert: str = "", client_key: str = "",
                 timeout: tuple[float, float] = (5.0, 15.0)):
        self.base_url = base_url.rstrip("/")
        self.timeout = timeout
        self.s = requests.Session()
        self.s.headers.update({"User-Agent": USER_AGENT, "Accept": "application/json"})
        if token:
            self.s.headers["Authorization"] = f"Bearer {token}"
        self.set_tls(ca_file=ca_file, client_cert=client_cert, client_key=client_key)

    def set_tls(self, *, ca_file: str = "", client_cert: str = "", client_key: str = "") -> None:
        if ca_file:
            self.s.verify = ca_file
        if client_cert:
            self.s.cert = (client_cert, client_key) if client_key else client_cert

    def close(self) -> None:
        self.s.close()

    def post(self, path: str, body: dict) -> Reply:
        raw = json.dumps(body, separators=(",", ":"), default=str).encode()
        headers = {"Content-Type": "application/json"}
        if len(raw) > 1024:
            raw = gzip.compress(raw, compresslevel=6)
            headers["Content-Encoding"] = "gzip"
        try:
            r = self.s.post(self.base_url + path, data=raw, headers=headers, timeout=self.timeout)
        except requests.RequestException as e:
            raise TransportError(str(e)) from e
        try:
            data = r.json() if r.content else {}
        except ValueError:
            data = {"_raw": r.text[:500]}
        retry_after = None
        if "Retry-After" in r.headers:
            try:
                val = float(r.headers["Retry-After"])
                if math.isfinite(val):
                    retry_after = val
            except ValueError:
                pass
        return Reply(r.status_code, data if isinstance(data, dict) else {"_data": data}, retry_after)
