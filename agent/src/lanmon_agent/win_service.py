"""Windows Service host for LanMon Agent (uses pywin32 when running under Windows SCM)."""
from __future__ import annotations

import logging
import os
import sys
import threading
from pathlib import Path

from .config import Config
from .service import Agent, setup_logging

SERVICE_NAME = "LanMonAgent"
SERVICE_DISPLAY_NAME = "LanMon Supervision Agent"
SERVICE_DESCRIPTION = "Collects host metrics, buffers offline history in SQLite, and checks in over HTTPS/mTLS."
DEFAULT_WINDOWS_CONFIG = Path(r"C:\ProgramData\LanMonAgent\agent.toml")
DEFAULT_LINUX_CONFIG = Path("/etc/lanmon-agent/agent.toml")

log = logging.getLogger(__name__)


def resolve_config_path() -> Path:
    env = os.environ.get("LANMON_CONFIG")
    if env:
        return Path(env)
    if sys.platform == "win32":
        try:
            import winreg
            key_path = rf"SYSTEM\CurrentControlSet\Services\{SERVICE_NAME}\Parameters"
            with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, key_path) as k:
                val = str(winreg.QueryValueEx(k, "ConfigPath")[0]).strip()
                if val:
                    return Path(val)
        except OSError:
            pass
        return DEFAULT_WINDOWS_CONFIG
    return DEFAULT_LINUX_CONFIG


LanMonAgentService = None

if sys.platform == "win32":
    try:
        import servicemanager
        import win32event
        import win32service
        import win32serviceutil

        class LanMonAgentService(win32serviceutil.ServiceFramework):
            _svc_name_ = SERVICE_NAME
            _svc_display_name_ = SERVICE_DISPLAY_NAME
            _svc_description_ = SERVICE_DESCRIPTION

            def __init__(self, args):
                super().__init__(args)
                self.stop_event = win32event.CreateEvent(None, 0, 0, None)
                self.agent: Agent | None = None
                self._failed = False

            def SvcStop(self):
                self.ReportServiceStatus(win32service.SERVICE_STOP_PENDING)
                if self.agent is not None:
                    self.agent.stop.set()
                win32event.SetEvent(self.stop_event)

            def SvcShutdown(self):
                self.SvcStop()

            def _run_agent(self):
                assert self.agent is not None
                try:
                    self.agent.run()
                except Exception as e:  # noqa: BLE001 - ensure SCM sees crash and can restart
                    self._failed = True
                    servicemanager.LogErrorMsg(f"{SERVICE_NAME} crashed: {e}")
                finally:
                    win32event.SetEvent(self.stop_event)

            def SvcDoRun(self):
                self.ReportServiceStatus(win32service.SERVICE_START_PENDING)
                cfg_path = resolve_config_path()
                try:
                    cfg = Config.load(cfg_path if cfg_path.exists() else None)
                    setup_logging(cfg, to_console=False)
                    self.agent = Agent(cfg)
                except Exception as e:
                    servicemanager.LogErrorMsg(f"{SERVICE_NAME} failed to initialize ({cfg_path}): {e}")
                    self.ReportServiceStatus(win32service.SERVICE_STOPPED)
                    return

                servicemanager.LogInfoMsg(f"{SERVICE_NAME} starting with config {cfg_path}")
                worker = threading.Thread(target=self._run_agent, name="lanmon-agent", daemon=False)
                worker.start()
                self.ReportServiceStatus(win32service.SERVICE_RUNNING)

                win32event.WaitForSingleObject(self.stop_event, win32event.INFINITE)
                self.agent.stop.set()
                worker.join(timeout=15)
                servicemanager.LogInfoMsg(f"{SERVICE_NAME} stopped")
                self.ReportServiceStatus(win32service.SERVICE_STOPPED)
                if self._failed:
                    sys.exit(1)
    except ImportError:
        pass


def handle_cli(args: list[str]) -> int:
    if sys.platform != "win32":
        print("Windows Service management is only supported on Windows; on Linux use agent/packaging/linux/install.sh (systemd).",
              file=sys.stderr)
        return 2
    if LanMonAgentService is None:
        print("pywin32 is required for Windows Service support.", file=sys.stderr)
        return 2
    import win32serviceutil
    win32serviceutil.HandleCommandLine(LanMonAgentService, argv=[sys.argv[0], *args])
    return 0


if __name__ == "__main__":
    if sys.platform == "win32" and len(sys.argv) == 1 and LanMonAgentService is not None:
        import servicemanager
        servicemanager.Initialize()
        servicemanager.PrepareToHostSingle(LanMonAgentService)
        servicemanager.StartServiceCtrlDispatcher()
    else:
        raise SystemExit(handle_cli(sys.argv[1:]))
