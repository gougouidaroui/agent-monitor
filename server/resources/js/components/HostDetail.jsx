import React, { useEffect, useState } from 'react';
import { api, formatAgo } from '../api';
import TelemetryChart from './TelemetryChart';

const COMMAND_LABELS = {
    ping: 'Ping',
    system_info: 'System info',
    list_processes: 'Processes',
    disk_usage: 'Disks',
    network_interfaces: 'Interfaces',
    list_services: 'Services',
};

function CommandResultView({ cmd }) {
    if (!cmd) return null;
    if (cmd.status === 'queued' || cmd.status === 'delivered') {
        return (
            <div className="cmd-output">
                Waiting for host check-in ({cmd.status}). Watched mode is active at 10s.
            </div>
        );
    }
    if (cmd.status !== 'ok') {
        return <div className="cmd-output mono">Command {cmd.status}: {cmd.error || 'No details returned'}</div>;
    }

    const r = cmd.result || {};
    if (Array.isArray(r.processes)) {
        return (
            <div className="cmd-output">
                <table className="ledger">
                    <thead>
                        <tr><th>PID</th><th>Process</th><th className="num">CPU</th><th className="num">RAM</th></tr>
                    </thead>
                    <tbody>
                        {r.processes.slice(0, 15).map((p) => (
                            <tr key={p.pid}>
                                <td className="mono">{p.pid}</td>
                                <td>{p.name}</td>
                                <td className="num">{p.cpu}%</td>
                                <td className="num">{p.mem_mb} MB</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        );
    }

    if (Array.isArray(r.disks)) {
        return (
            <div className="cmd-output">
                <table className="ledger">
                    <thead>
                        <tr><th>Mount</th><th>Device</th><th className="num">Used</th><th className="num">Pct</th></tr>
                    </thead>
                    <tbody>
                        {r.disks.map((d) => (
                            <tr key={`${d.device}-${d.mount}`}>
                                <td className="mono">{d.mount}</td>
                                <td className="mono">{d.device}</td>
                                <td className="num">{d.used_gb}/{d.total_gb} GB</td>
                                <td className="num">{d.percent}%</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        );
    }

    if (Array.isArray(r.interfaces)) {
        return (
            <div className="cmd-output">
                <table className="ledger">
                    <thead>
                        <tr><th>Interface</th><th>State</th><th>Addresses</th></tr>
                    </thead>
                    <tbody>
                        {r.interfaces.map((i) => (
                            <tr key={i.name}>
                                <td className="mono">{i.name}</td>
                                <td><span className={`tag ${i.up ? 'tag-online' : 'tag-offline'}`}>{i.up ? 'Up' : 'Down'}</span></td>
                                <td className="mono">{(i.addresses || []).map((a) => a.address).slice(0, 3).join(', ')}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        );
    }

    if (Array.isArray(r.services)) {
        return (
            <div className="cmd-output">
                <table className="ledger">
                    <thead>
                        <tr><th>Service</th><th>State</th></tr>
                    </thead>
                    <tbody>
                        {r.services.slice(0, 25).map((s, idx) => (
                            <tr key={`${s.name}-${idx}`}>
                                <td className="mono">{s.name}</td>
                                <td>{s.active || s.status}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        );
    }

    return <pre className="cmd-output mono" style={{ margin: 0 }}>{JSON.stringify(r, null, 2)}</pre>;
}

export default function HostDetail({ agentId, commandTypes, onClose, onRevoked }) {
    const [detail, setDetail] = useState(null);
    const [metrics, setMetrics] = useState(null);
    const [range, setRange] = useState('1h');
    const [selectedCmdId, setSelectedCmdId] = useState(null);
    const [busyCmd, setBusyCmd] = useState('');
    const [error, setError] = useState('');

    async function loadDetail() {
        try {
            const d = await api(`/api/ui/agents/${agentId}`);
            setDetail(d);
            setError('');
        } catch (e) {
            setError(e.message);
        }
    }

    useEffect(() => {
        let active = true;
        setSelectedCmdId(null);

        async function fetchDetail() {
            try {
                const d = await api(`/api/ui/agents/${agentId}`);
                if (!active) return;
                setDetail(d);
                setError('');
            } catch (e) {
                if (!active) return;
                setError(e.message);
            }
        }

        fetchDetail();
        api(`/api/ui/agents/${agentId}/watch`, { method: 'POST' }).catch(() => {});

        const detailTimer = setInterval(fetchDetail, 5000);
        const watchTimer = setInterval(() => {
            api(`/api/ui/agents/${agentId}/watch`, { method: 'POST' }).catch(() => {});
        }, 60000);

        return () => {
            active = false;
            clearInterval(detailTimer);
            clearInterval(watchTimer);
        };
    }, [agentId]);

    useEffect(() => {
        let active = true;

        async function fetchMetrics() {
            try {
                const m = await api(`/api/ui/agents/${agentId}/metrics?range=${range}`);
                if (!active) return;
                setMetrics(m);
            } catch {
                // keep last chart on transient failure
            }
        }

        fetchMetrics();
        const metricsTimer = setInterval(fetchMetrics, 5000);

        return () => {
            active = false;
            clearInterval(metricsTimer);
        };
    }, [agentId, range]);

    async function runCommand(type) {
        setBusyCmd(type);
        setError('');
        try {
            const res = await api(`/api/ui/agents/${agentId}/commands`, {
                method: 'POST',
                body: JSON.stringify({ type, args: type === 'list_processes' ? { top: 20 } : {} }),
            });
            setSelectedCmdId(res.command.id);
            await loadDetail();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusyCmd('');
        }
    }

    async function handleRevoke() {
        if (!window.confirm(`Revoke ${detail.agent.hostname} and its client certificates?`)) return;
        try {
            await api(`/api/ui/agents/${agentId}/revoke`, { method: 'POST' });
            onRevoked();
        } catch (e) {
            setError(e.message);
        }
    }

    if (!detail) {
        return (
            <div className="plate detail-pane">
                <div className="plate-body">{error ? <div className="banner banner-fault">{error}</div> : 'Loading host telemetry...'}</div>
            </div>
        );
    }

    const { agent, commands, events } = detail;
    const activeCmd = commands.find((c) => c.id === selectedCmdId) || commands[0] || null;

    return (
        <aside className="plate detail-pane" aria-label={`Details for ${agent.hostname}`}>
            <div className="plate-head">
                <div>
                    <h2 className="plate-title">{agent.hostname}</h2>
                    <div className="host-meta">
                        {agent.os || 'Unknown OS'} {agent.arch ? `(${agent.arch})` : ''} {agent.ip || ''}
                    </div>
                </div>
                <div className="controls">
                    <span className={`tag tag-${agent.status}`}>{agent.status === 'online' ? 'Online' : 'Offline'}</span>
                    <button type="button" className="btn btn-sm btn-danger" onClick={handleRevoke}>Revoke</button>
                    <button type="button" className="btn btn-sm" onClick={onClose}>Close</button>
                </div>
            </div>

            {error && <div className="plate-body" style={{ paddingBottom: 0 }}><div className="banner banner-fault">{error}</div></div>}

            <div className="kv-grid">
                <div>
                    <div className="kv-label">Check-in pace</div>
                    <div className="kv-value">{agent.current_interval}s {agent.watched ? '(watched)' : ''}</div>
                </div>
                <div>
                    <div className="kv-label">Last check-in</div>
                    <div className="kv-value">{formatAgo(agent.last_seen_at)}</div>
                </div>
                <div>
                    <div className="kv-label">Outbox backlog</div>
                    <div className="kv-value">{agent.backlog} rows</div>
                </div>
                <div>
                    <div className="kv-label">Client cert</div>
                    <div className="kv-value">{agent.cert_expires_at ? agent.cert_expires_at.slice(0, 10) : 'Token only'}</div>
                </div>
            </div>

            <div className="section-block">
                <div className="section-head">
                    <h3 className="section-title">Telemetry history</h3>
                    <div className="segmented" role="group" aria-label="Time range">
                        {['1h', '6h', '24h', '7d'].map((r) => (
                            <button key={r} type="button" aria-pressed={range === r} onClick={() => setRange(r)}>{r}</button>
                        ))}
                    </div>
                </div>
                <TelemetryChart data={metrics} />
            </div>

            <div className="section-block">
                <div className="section-head">
                    <h3 className="section-title">On-demand diagnostics</h3>
                </div>
                <div className="cmd-grid">
                    {(commandTypes || []).map((t) => (
                        <button key={t} type="button" className="btn btn-sm" disabled={busyCmd === t} onClick={() => runCommand(t)}>
                            {busyCmd === t ? 'Queuing...' : (COMMAND_LABELS[t] || t)}
                        </button>
                    ))}
                </div>
                {commands.length > 0 && (
                    <div style={{ marginBottom: 8, display: 'flex', flexWrap: 'wrap', gap: 6 }}>
                        {commands.slice(0, 6).map((c) => (
                            <button
                                key={c.id}
                                type="button"
                                className="btn btn-sm"
                                style={{ borderColor: activeCmd?.id === c.id ? 'var(--signal)' : undefined }}
                                onClick={() => setSelectedCmdId(c.id)}
                            >
                                #{c.id} {COMMAND_LABELS[c.type] || c.type}
                                <span className={`tag tag-${c.status}`}>{c.status}</span>
                            </button>
                        ))}
                    </div>
                )}
                <CommandResultView cmd={activeCmd} />
            </div>

            <div className="section-block">
                <div className="section-head">
                    <h3 className="section-title">Recent events</h3>
                </div>
                {events.length === 0 ? (
                    <div style={{ fontSize: 13, color: 'var(--muted)' }}>No recorded events yet.</div>
                ) : (
                    <table className="ledger">
                        <tbody>
                            {events.slice(0, 8).map((ev) => (
                                <tr key={ev.id}>
                                    <td style={{ paddingLeft: 0 }}><span className="tag">{ev.type}</span></td>
                                    <td className="mono" style={{ fontSize: 12, color: 'var(--muted)' }}>
                                        {ev.details ? JSON.stringify(ev.details) : ''}
                                    </td>
                                    <td className="num" style={{ paddingRight: 0 }}>{formatAgo(ev.created_at)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
        </aside>
    );
}
