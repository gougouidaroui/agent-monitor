"""CLI entry point:  python -m lanmon_agent [--config agent.toml] {run|enroll|sample|status|check-config|service}"""
from __future__ import annotations

import argparse
import json
from pathlib import Path

from .collectors import Collector
from .config import Config, Identity
from .service import Agent, check_config, enroll, setup_logging
from .store import Store


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(prog="lanmon-agent")
    p.add_argument("--config", "-c", type=Path, default=None, help="path to agent.toml")
    sub = p.add_subparsers(dest="cmd", required=True)
    sub.add_parser("run", help="run the agent in the foreground (use this from systemd / a Windows service)")
    sub.add_parser("enroll", help="enroll with the server using enrollment_token, then exit")
    sub.add_parser("sample", help="print one metrics sample as JSON and exit")
    sub.add_parser("status", help="show identity and outbox state")
    sub.add_parser("check-config", help="validate config, TLS files, and data directory permissions")
    svc = sub.add_parser("service", help="manage Windows Service (install|start|stop|restart|remove)")
    svc.add_argument("service_args", nargs=argparse.REMAINDER)
    a = p.parse_args(argv)

    if a.cmd == "service":
        from .win_service import handle_cli
        return handle_cli(a.service_args)

    cfg = Config.load(a.config)
    if a.cmd == "check-config":
        errors = check_config(cfg)
        if errors:
            for err in errors:
                print(f"ERROR: {err}")
            return 1
        print(f"OK (server={cfg.server_url}, data_dir={cfg.data_dir})")
        return 0
    if a.cmd == "sample":
        import time
        c = Collector()
        time.sleep(1)
        print(json.dumps(c.collect(), indent=2))
        return 0
    if a.cmd == "status":
        ident = Identity.load(cfg.data_dir)
        st = Store(cfg.data_dir / "agent.db")
        print(json.dumps({
            "server_url": cfg.server_url,
            "agent_id": ident.agent_id if ident else None,
            "cert_expires_at": ident.cert_expires_at if ident else None,
            "outbox_rows": st.count(),
            "pending_results": len(st.pending_results(1000)),
            "interval": st.get("interval"),
            "config_version": st.get("config_version"),
        }, indent=2))
        return 0

    setup_logging(cfg)
    if a.cmd == "enroll":
        enroll(cfg)
        return 0
    Agent(cfg).run()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
