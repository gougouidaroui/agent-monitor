import random
from datetime import datetime, timezone

import pytest

from lanmon_agent.checkin import CheckinLoop
from lanmon_agent.store import Store
from lanmon_agent.transport import Reply, TransportError

NOW = datetime(2026, 12, 1, 12, 0, 0, tzinfo=timezone.utc)


class FakeTransport:
    def __init__(self, *replies):
        self.replies = list(replies)
        self.bodies = []

    def post(self, path, body):
        assert path == "/api/v1/checkin"
        self.bodies.append(body)
        r = self.replies.pop(0)
        if isinstance(r, Exception):
            raise r
        return r


class FakeExecutor:
    def __init__(self):
        self.submitted = []

    def submit(self, cmd):
        self.submitted.append(cmd)


def ok(**data):
    return Reply(200, {"stored": 0, "server_time": "2026-12-01T12:00:01Z", **data})


@pytest.fixture
def store(tmp_path):
    s = Store(tmp_path / "a.db")
    yield s
    s.close()


def make(store, *replies, **kw):
    t, ex = FakeTransport(*replies), FakeExecutor()
    loop = CheckinLoop(store, t, ex, "agent-1", rng=random.Random(1), now=lambda: NOW, **kw)
    return loop, t, ex


def test_success_deletes_sent_batch_and_results(store):
    for _ in range(3):
        store.add_sample(NOW, {"cpu": 1})
    store.add_result(5, {"command_id": 5, "status": "ok"})
    loop, t, _ = make(store, ok(next_interval=30))
    delay = loop.run_once()
    assert len(t.bodies[0]["samples"]) == 3
    assert t.bodies[0]["results"][0]["command_id"] == 5
    assert store.count() == 0 and store.pending_results() == []
    assert 24 <= delay <= 36  # 30 ± 20%


def test_rows_added_during_request_are_kept(store):
    store.add_sample(NOW, {"cpu": 1})

    class AddWhilePosting(FakeTransport):
        def post(self, path, body):
            store.add_sample(NOW, {"cpu": 2})
            return super().post(path, body)

    loop = CheckinLoop(store, AddWhilePosting(ok()), FakeExecutor(), "a", now=lambda: NOW)
    loop.run_once()
    assert store.count() == 1


@pytest.mark.parametrize("reply", [TransportError("refused"), Reply(500, {}), Reply(503, {})])
def test_failures_keep_data_and_back_off(store, reply):
    store.add_sample(NOW, {"cpu": 1})
    loop, _, _ = make(store, reply, reply, reply)
    loop.run_once(); loop.run_once(); loop.run_once()
    assert store.count() == 1
    assert loop.failures == 3


def test_retry_after_is_honored(store):
    loop, _, _ = make(store, Reply(429, {}, retry_after=42))
    assert loop.run_once() == 42


def test_unauthorized_keeps_data_and_notifies(store):
    store.add_sample(NOW, {"cpu": 1})
    called = []
    loop, _, _ = make(store, Reply(401, {}), on_unauthorized=lambda: called.append(1))
    assert loop.run_once() == 300
    assert called == [1] and store.count() == 1


@pytest.mark.parametrize("asked,expected", [(1, 10), (9999, 300), (45, 45)])
def test_server_interval_is_clamped_and_persisted(store, asked, expected):
    loop, _, _ = make(store, ok(next_interval=asked))
    loop.run_once()
    assert loop.interval == expected
    assert store.get("interval") == str(expected)


def test_commands_run_once_even_if_redelivered(store):
    cmd = {"id": 9, "type": "ping", "args": {}, "timeout": 5}
    loop, _, ex = make(store, ok(commands=[cmd]), ok(commands=[cmd]))
    loop.run_once(); loop.run_once()
    assert ex.submitted == [cmd]


def test_config_applied_when_version_changes(store):
    got = []
    loop, t, _ = make(store, ok(config_version=3, config={"sample_interval": 5}), ok(config_version=3, config=None),
                      on_config=got.append)
    loop.run_once(); loop.run_once()
    assert got == [{"sample_interval": 5}]
    assert t.bodies[1]["config_version"] == 3


def test_clock_skew_is_tracked(store):
    loop, _, _ = make(store, Reply(200, {"server_time": "2026-12-01T12:02:00Z"}))
    loop.run_once()
    assert loop.clock_skew_s == 120


def test_high_failure_count_does_not_overflow_backoff(store):
    loop, _, _ = make(store, TransportError("down"))
    loop.failures = 2000
    delay = loop.run_once()
    assert delay <= loop.backoff_cap


def test_retry_after_is_clamped_and_null_next_interval_ignored(store):
    loop, _, _ = make(store, Reply(429, {}, retry_after=0), ok(next_interval=None))
    assert loop.run_once() == 1.0
    prev_interval = loop.interval
    loop.run_once()
    assert loop.interval == prev_interval
