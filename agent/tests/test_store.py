from datetime import datetime, timedelta, timezone

import pytest

from lanmon_agent.store import Store, iso


@pytest.fixture
def store(tmp_path):
    s = Store(tmp_path / "agent.db")
    yield s
    s.close()


T0 = datetime(2026, 12, 1, 8, 0, 0, tzinfo=timezone.utc)


def test_seq_is_monotonic_and_survives_reopen(tmp_path):
    s = Store(tmp_path / "a.db")
    assert [s.add_sample(T0, {"cpu": 1}) for _ in range(3)] == [1, 2, 3]
    s.delete_samples([1, 2, 3])
    s.close()
    s = Store(tmp_path / "a.db")
    assert s.add_sample(T0, {"cpu": 1}) == 4  # deleting rows never makes seq go backwards
    s.close()


def test_batch_is_oldest_first_and_respects_limits(store):
    store.add_sample(T0 + timedelta(minutes=5), {"cpu": 2})
    store.add_sample(T0, {"cpu": 1})
    batch = store.next_batch()
    assert [b["m"]["cpu"] for b in batch] == [1, 2]
    assert len(store.next_batch(max_rows=1)) == 1
    for _ in range(50):
        store.add_sample(T0, {"cpu": 1, "pad": "x" * 100})
    assert 1 <= len(store.next_batch(max_bytes=500)) < 10


def test_rollup_collapses_old_complete_hours(store):
    for i, v in enumerate([10, 20, 30]):
        store.add_sample(T0 + timedelta(minutes=i * 10), {"cpu": v, "mem": 50})
    store.add_sample(T0 + timedelta(hours=1, minutes=5), {"cpu": 99})   # 09:xx: also old enough
    recent = store.add_sample(T0 + timedelta(hours=3), {"cpu": 5})       # 11:00: too recent
    collapsed = store.rollup(now=T0 + timedelta(hours=3, minutes=30), older_than_s=3600)
    assert collapsed == 4
    rows = {(r["kind"], r["ts"]): r for r in store.next_batch()}
    h8 = rows[("hourly", "2026-12-01T08:00:00Z")]
    assert h8["m"]["cpu"] == [10.0, 20.0, 30.0]
    assert h8["m"]["mem"] == [50.0, 50.0, 50.0]
    assert h8["m"]["_n"] == 3
    assert h8["seq"] > recent  # hourly rows get fresh seqs
    assert ("hourly", "2026-12-01T09:00:00Z") in rows
    assert ("raw", iso(T0 + timedelta(hours=3))) in rows


def test_rollup_skips_inflight_rows(store):
    store.add_sample(T0, {"cpu": 1})
    batch = store.next_batch()  # now in flight
    assert store.rollup(now=T0 + timedelta(hours=5)) == 0
    store.release_inflight([b["seq"] for b in batch])
    assert store.rollup(now=T0 + timedelta(hours=5)) == 1


def test_rollup_skips_partial_inflight_hour(store):
    store.add_sample(T0, {"cpu": 10})
    store.add_sample(T0 + timedelta(minutes=10), {"cpu": 20})
    batch = store.next_batch(max_rows=1)  # only first row in 08:xx is in flight
    assert store.rollup(now=T0 + timedelta(hours=5)) == 0
    store.release_inflight([b["seq"] for b in batch])
    assert store.rollup(now=T0 + timedelta(hours=5)) == 2


def test_enforce_cap_drops_oldest(store):
    for i in range(10):
        store.add_sample(T0 + timedelta(minutes=i), {"cpu": i})
    store.add_sample(T0 - timedelta(days=40), {"cpu": -1})
    dropped = store.enforce_cap(now=T0, max_rows=5, max_age_days=30)
    assert dropped == 6
    assert [b["m"]["cpu"] for b in store.next_batch()] == [5, 6, 7, 8, 9]


def test_seen_commands_and_results(store):
    assert store.mark_seen(7) is True
    assert store.mark_seen(7) is False
    store.add_result(7, {"command_id": 7, "status": "ok"})
    store.add_result(7, {"command_id": 7, "status": "late duplicate"})
    assert store.pending_results() == [{"command_id": 7, "status": "ok"}]
    store.delete_results([7])
    assert store.pending_results() == []
