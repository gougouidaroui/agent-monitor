import gzip
import json
import threading
import time
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, HTTPServer

import pytest

from lanmon_agent.commands import HANDLERS, CommandExecutor
from lanmon_agent.store import Store, iso
from lanmon_agent.transport import Transport, TransportError


@pytest.fixture
def store(tmp_path):
    s = Store(tmp_path / "a.db")
    yield s
    s.close()


def wait_result(store, cid, timeout=5.0):
    end = time.time() + timeout
    while time.time() < end:
        for r in store.pending_results():
            if r["command_id"] == cid:
                return r
        time.sleep(0.02)
    raise AssertionError(f"no result for {cid}")


def test_executor_statuses(store):
    handlers = {
        "ok": lambda a: {"echo": a},
        "boom": lambda a: 1 / 0,
        "slow": lambda a: time.sleep(2) or {"late": True},
    }
    ex = CommandExecutor(store, handlers=handlers)
    past = iso(datetime.now(timezone.utc) - timedelta(minutes=1))
    ex.submit({"id": 1, "type": "ok", "args": {"x": 1}})
    ex.submit({"id": 2, "type": "boom"})
    ex.submit({"id": 3, "type": "rm -rf /"})
    ex.submit({"id": 4, "type": "ok", "expires_at": past})
    ex.submit({"id": 5, "type": "slow", "timeout": 0.2})
    assert wait_result(store, 1)["data"] == {"echo": {"x": 1}}
    assert wait_result(store, 2)["status"] == "error"
    assert wait_result(store, 3)["status"] == "unknown"
    assert wait_result(store, 4)["status"] == "expired"
    assert wait_result(store, 5)["status"] == "timeout"
    ex.shutdown()


@pytest.mark.parametrize("name", ["ping", "system_info", "disk_usage", "network_interfaces", "list_processes"])
def test_builtin_handlers_return_json_serializable(name):
    data = HANDLERS[name]({"top": 5})
    json.dumps(data)


class _Echo(BaseHTTPRequestHandler):
    def do_POST(self):
        raw = self.rfile.read(int(self.headers["Content-Length"]))
        if self.headers.get("Content-Encoding") == "gzip":
            raw = gzip.decompress(raw)
        body = json.loads(raw)
        out = json.dumps({"echo_len": len(body["samples"]), "auth": self.headers.get("Authorization"),
                          "ua": self.headers.get("User-Agent")}).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(out)))
        self.end_headers()
        self.wfile.write(out)

    def log_message(self, *a):
        pass


def test_transport_gzips_and_authenticates():
    srv = HTTPServer(("127.0.0.1", 0), _Echo)
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    try:
        t = Transport(f"http://127.0.0.1:{srv.server_port}", token="secret")
        r = t.post("/api/v1/checkin", {"samples": [{"m": {"cpu": i}} for i in range(500)]})
        assert r.status == 200
        assert r.data["echo_len"] == 500
        assert r.data["auth"] == "Bearer secret"
        assert r.data["ua"].startswith("lanmon-agent/")
    finally:
        srv.shutdown()


def test_transport_network_error():
    with pytest.raises(TransportError):
        Transport("http://127.0.0.1:1", timeout=(0.5, 0.5)).post("/x", {})


def test_executor_bounds_final_command_ids():
    class _StubStore:
        def __init__(self):
            self.calls = []

        def add_result(self, cid, res):
            self.calls.append((cid, res))

    stub = _StubStore()
    ex = CommandExecutor(stub, handlers={})
    try:
        for cid in range(1, 506):
            ex._finish(cid, "ok", data={"i": cid})
        assert len(ex._final) == 500
        assert 1 not in ex._final and 5 not in ex._final
        assert 6 in ex._final and 505 in ex._final
        assert len(stub.calls) == 505

        ex._finish(505, "error", error="late")
        assert len(stub.calls) == 505
    finally:
        ex.shutdown()


def test_executor_handles_null_timeout_and_cancels_timers_on_shutdown(tmp_path):
    st = Store(tmp_path / "c.db")
    gate = threading.Event()
    ex = CommandExecutor(st, handlers={"ok": lambda a: {"ok": True}, "wait": lambda a: gate.wait(2) or {}})
    ex.submit({"id": 1, "type": "ok", "timeout": None})
    assert wait_result(st, 1)["status"] == "ok"
    ex.submit({"id": 2, "type": "wait", "timeout": 10})
    gate.set()
    ex.shutdown()
    assert ex._timers == set()
    st.close()
