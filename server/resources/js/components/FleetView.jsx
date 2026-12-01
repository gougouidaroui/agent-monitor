import React, { useState } from 'react';
import { formatAgo, formatPct, maxDisk, meterTone } from '../api';
import HostDetail from './HostDetail';

function MeterCell({ value }) {
    if (value === null || value === undefined) return <td className="num">—</td>;
    const tone = meterTone(value);
    return (
        <td className="num">
            <span className="meter">
                <span className="meter-track" aria-hidden="true">
                    <span className={`meter-fill ${tone}`} style={{ width: `${Math.min(100, Math.max(0, value))}%`, display: 'block' }} />
                </span>
                <span>{formatPct(value)}</span>
            </span>
        </td>
    );
}

export default function FleetView({ data, onRefresh, onGoEnroll }) {
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');
    const [selectedId, setSelectedId] = useState(null);

    const summary = data?.summary || { total: 0, online: 0, offline: 0, firing_alerts: 0 };
    const agents = (data?.agents || []).filter((a) => {
        if (statusFilter !== 'all' && a.status !== statusFilter) return false;
        if (!search.trim()) return true;
        const q = search.toLowerCase();
        return (a.hostname || '').toLowerCase().includes(q)
            || (a.ip || '').toLowerCase().includes(q)
            || (a.os || '').toLowerCase().includes(q);
    });

    const strainedCount = (data?.agents || []).filter((a) => a.status === 'online' && a.firing_alerts_count > 0).length;
    const healthyCount = Math.max(0, summary.online - strainedCount);
    const total = Math.max(1, summary.total);

    return (
        <div>
            <div className="page-head">
                <div>
                    <h1 className="page-title">Fleet status</h1>
                    <p className="page-note">Agents push metrics on their server-assigned interval. Selecting a host switches it to 10s watched cadence.</p>
                </div>
                <button type="button" className="btn" onClick={onRefresh}>Refresh now</button>
            </div>

            <section className="fleet-strip" aria-label="Fleet health distribution">
                <div className="fleet-strip-top">
                    <div className="fleet-counts">
                        <span><strong>{summary.total}</strong>hosts enrolled</span>
                        <span><strong>{healthyCount}</strong>healthy</span>
                        <span><strong>{strainedCount}</strong>with active alerts</span>
                        <span><strong>{summary.offline}</strong>offline</span>
                    </div>
                    <span className="mono" style={{ fontSize: 12, color: 'var(--muted)' }}>
                        {summary.firing_alerts} firing alert{summary.firing_alerts === 1 ? '' : 's'}
                    </span>
                </div>
                <div className="fleet-bar" role="presentation">
                    {summary.total > 0 && (
                        <>
                            <div className="fleet-bar-seg seg-online" style={{ width: `${(healthyCount / total) * 100}%` }} />
                            <div className="fleet-bar-seg seg-warn" style={{ width: `${(strainedCount / total) * 100}%` }} />
                            <div className="fleet-bar-seg seg-offline" style={{ width: `${(summary.offline / total) * 100}%` }} />
                        </>
                    )}
                </div>
            </section>

            <div className={`workbench ${selectedId ? 'has-detail' : ''}`}>
                <section className="plate">
                    <div className="plate-head">
                        <div className="controls">
                            <input
                                type="search"
                                className="input"
                                placeholder="Filter by hostname, IP, or OS"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                aria-label="Filter hosts"
                            />
                            <div className="segmented" role="group" aria-label="Filter by status">
                                {['all', 'online', 'offline'].map((st) => (
                                    <button key={st} type="button" aria-pressed={statusFilter === st} onClick={() => setStatusFilter(st)}>
                                        {st === 'all' ? 'All' : st === 'online' ? 'Online' : 'Offline'}
                                    </button>
                                ))}
                            </div>
                        </div>
                        <span className="mono" style={{ fontSize: 12, color: 'var(--muted)' }}>{agents.length} shown</span>
                    </div>

                    {agents.length === 0 ? (
                        <div className="empty-state">
                            <strong>{summary.total === 0 ? 'No hosts enrolled yet' : 'No hosts match the current filter'}</strong>
                            {summary.total === 0 ? (
                                <>
                                    Issue an enrollment token and run the Linux or Windows installer to connect your first machine.
                                    <div style={{ marginTop: 12 }}>
                                        <button type="button" className="btn btn-primary" onClick={onGoEnroll}>Open enrollment</button>
                                    </div>
                                </>
                            ) : (
                                'Clear the search field or switch the status filter back to All.'
                            )}
                        </div>
                    ) : (
                        <div className="table-wrap">
                            <table className="ledger">
                                <thead>
                                    <tr>
                                        <th>Host</th>
                                        <th>OS</th>
                                        <th className="num">CPU</th>
                                        <th className="num">Memory</th>
                                        <th className="num">Peak disk</th>
                                        <th className="num">Alerts</th>
                                        <th className="num">Last seen</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {agents.map((a) => {
                                        const m = a.last_metrics || {};
                                        return (
                                            <tr
                                                key={a.id}
                                                className={`is-selectable ${selectedId === a.id ? 'is-selected' : ''}`}
                                                onClick={() => setSelectedId(a.id)}
                                            >
                                                <td>
                                                    <div className="host-name">
                                                        <span className={`dot dot-${a.status}`} aria-hidden="true" />
                                                        {a.hostname}
                                                    </div>
                                                    <div className="host-meta">{a.ip || 'No IP'}</div>
                                                </td>
                                                <td>{a.os || '—'}</td>
                                                <MeterCell value={m.cpu} />
                                                <MeterCell value={m.mem} />
                                                <MeterCell value={maxDisk(m)} />
                                                <td className="num">
                                                    {a.firing_alerts_count > 0 ? (
                                                        <span className="tag tag-critical">{a.firing_alerts_count}</span>
                                                    ) : '0'}
                                                </td>
                                                <td className="num">{formatAgo(a.last_seen_at)}</td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                {selectedId && (
                    <HostDetail
                        agentId={selectedId}
                        commandTypes={data?.command_types}
                        onClose={() => setSelectedId(null)}
                        onRevoked={() => {
                            setSelectedId(null);
                            onRefresh();
                        }}
                    />
                )}
            </div>
        </div>
    );
}
