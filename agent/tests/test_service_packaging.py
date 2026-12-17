import threading
import time

from lanmon_agent.__main__ import main
from lanmon_agent.config import Config
from lanmon_agent.service import Agent, check_config, setup_logging
from lanmon_agent.store import Store
from lanmon_agent.win_service import handle_cli, resolve_config_path


def test_check_config_detects_missing_files_and_valid_setup(tmp_path):
    cfg = Config(server_url="https://monitor.lan", data_dir=tmp_path / "data", ca_file=str(tmp_path / "missing.crt"))
    errs = check_config(cfg)
    assert any("ca_file not found" in e for e in errs)
    assert any("enrollment_token is empty" in e for e in errs)

    ca = tmp_path / "ca.crt"
    ca.write_text("dummy", "utf-8")
    toml = tmp_path / "agent.toml"
    toml.write_text(f'server_url = "https://monitor.lan"\nenrollment_token = "enr_1"\nca_file = "ca.crt"\ndata_dir = "data"\n', "utf-8")
    assert main(["--config", str(toml), "check-config"]) == 0


def test_agent_collects_samples_while_unenrolled_and_stops_cleanly(tmp_path):
    cfg = Config(server_url="http://127.0.0.1:1", enrollment_token="", data_dir=tmp_path / "data", sample_interval=1)
    setup_logging(cfg, to_console=False)
    agent = Agent(cfg)
    t = threading.Thread(target=agent.run, daemon=True)
    t.start()

    deadline = time.time() + 5
    while time.time() < deadline:
        # Check via a second read connection (WAL allows concurrent readers)
        st = Store(cfg.data_dir / "agent.db")
        n = st.count()
        st.close()
        if n >= 1:
            break
        time.sleep(0.1)

    agent.stop.set()
    t.join(timeout=5)
    assert not t.is_alive()

    st = Store(cfg.data_dir / "agent.db")
    assert st.count() >= 1
    st.close()


def test_resolve_config_path_respects_env(monkeypatch, tmp_path):
    p = tmp_path / "custom.toml"
    monkeypatch.setenv("LANMON_CONFIG", str(p))
    assert resolve_config_path() == p


def test_service_cli_on_non_windows():
    assert handle_cli(["status"]) == 2


def test_config_load_handles_utf8_bom(tmp_path):
    toml = tmp_path / "bom.toml"
    toml.write_bytes(b'\xef\xbb\xbfserver_url = "https://monitor.lan"\ndata_dir = "data"\n')
    cfg = Config.load(toml)
    assert cfg.server_url == "https://monitor.lan"


def test_collector_handles_missing_net_io_counters(monkeypatch):
    from lanmon_agent.collectors import Collector
    import lanmon_agent.collectors as col_mod

    monkeypatch.setattr(col_mod.psutil, "net_io_counters", lambda: None)
    c = Collector()
    m = c.collect()
    assert "cpu" in m
    assert "net.rx_bps" not in m
