import React, { useEffect, useState } from 'react';
import { api, formatAgo } from '../api';

const EMPTY_RULE = {
    name: '',
    metric: 'cpu',
    operator: '>',
    threshold: '90',
    recover_threshold: '80',
    for_seconds: '120',
    cooldown_seconds: '300',
    severity: 'warning',
};

export default function AlertsView({ onCountChange }) {
    const [alerts, setAlerts] = useState([]);
    const [rules, setRules] = useState([]);
    const [filter, setFilter] = useState('firing');
    const [form, setForm] = useState(EMPTY_RULE);
    const [saving, setSaving] = useState(false);
    const [notice, setNotice] = useState('');
    const [error, setError] = useState('');

    async function load() {
        try {
            const res = await api(`/api/ui/alerts${filter === 'all' ? '' : `?status=${filter}`}`);
            setAlerts(res.alerts || []);
            setRules(res.rules || []);
            onCountChange();
        } catch (e) {
            setError(e.message);
        }
    }

    useEffect(() => {
        load();
    }, [filter]);

    async function handleAck(id) {
        setError('');
        try {
            await api(`/api/ui/alerts/${id}/ack`, { method: 'POST' });
            setNotice(`Acknowledged alert #${id}.`);
            await load();
        } catch (e) {
            setError(e.message);
        }
    }

    async function handleAddRule(e) {
        e.preventDefault();
        setSaving(true);
        setError('');
        setNotice('');
        try {
            const payload = {
                name: form.name.trim() || `${form.metric} alert`,
                metric: form.metric.trim(),
                operator: form.operator,
                threshold: form.metric === 'offline' ? null : Number(form.threshold),
                recover_threshold: form.metric === 'offline' || form.recover_threshold === '' ? null : Number(form.recover_threshold),
                for_seconds: Number(form.for_seconds || 0),
                cooldown_seconds: Number(form.cooldown_seconds || 300),
                severity: form.severity,
            };
            await api('/api/ui/rules', { method: 'POST', body: JSON.stringify(payload) });
            setForm(EMPTY_RULE);
            setNotice('Rule saved.');
            await load();
        } catch (err) {
            setError(err.message);
        } finally {
            setSaving(false);
        }
    }

    async function toggleRule(rule) {
        try {
            await api(`/api/ui/rules/${rule.id}`, {
                method: 'PATCH',
                body: JSON.stringify({ enabled: !rule.enabled }),
            });
            await load();
        } catch (err) {
            setError(err.message);
        }
    }

    async function deleteRule(rule) {
        if (!window.confirm(`Delete alert rule "${rule.name}"?`)) return;
        try {
            await api(`/api/ui/rules/${rule.id}`, { method: 'DELETE' });
            await load();
        } catch (err) {
            setError(err.message);
        }
    }

    return (
        <div className="stack">
            <div className="page-head" style={{ marginBottom: 0 }}>
                <div>
                    <h1 className="page-title">Alerts and rules</h1>
                    <p className="page-note">Rules evaluate sustained windows with optional hysteresis recovery and notification cooldowns.</p>
                </div>
                <button type="button" className="btn" onClick={load}>Refresh</button>
            </div>

            {error && <div className="banner banner-fault">{error}</div>}
            {notice && <div className="banner banner-ok">{notice}</div>}

            <section className="plate">
                <div className="plate-head">
                    <h2 className="plate-title">Incidents</h2>
                    <div className="segmented" role="group" aria-label="Filter incidents">
                        {['firing', 'resolved', 'all'].map((f) => (
                            <button key={f} type="button" aria-pressed={filter === f} onClick={() => setFilter(f)}>
                                {f === 'firing' ? 'Firing' : f === 'resolved' ? 'Resolved' : 'All'}
                            </button>
                        ))}
                    </div>
                </div>
                {alerts.length === 0 ? (
                    <div className="empty-state">
                        <strong>No {filter === 'all' ? '' : `${filter} `}alerts</strong>
                        Alerts appear here when a host breaches a rule for its sustained window.
                    </div>
                ) : (
                    <div className="table-wrap">
                        <table className="ledger">
                            <thead>
                                <tr>
                                    <th>Severity</th>
                                    <th>Host</th>
                                    <th>Summary</th>
                                    <th className="num">Peak</th>
                                    <th className="num">Fired</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {alerts.map((a) => (
                                    <tr key={a.id}>
                                        <td><span className={`tag tag-${a.severity}`}>{a.severity}</span></td>
                                        <td className="mono">{a.agent?.hostname || `#${a.agent_id}`}</td>
                                        <td>{a.summary}</td>
                                        <td className="num">{a.peak_value ?? '—'}</td>
                                        <td className="num">{formatAgo(a.fired_at)}</td>
                                        <td>
                                            {a.status === 'firing' ? (
                                                a.acknowledged_at ? (
                                                    <span className="tag">Acked</span>
                                                ) : (
                                                    <button type="button" className="btn btn-sm" onClick={() => handleAck(a.id)}>Acknowledge</button>
                                                )
                                            ) : (
                                                <span className="tag tag-ok">Resolved</span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>

            <section className="plate">
                <div className="plate-head">
                    <h2 className="plate-title">Alert rules</h2>
                    <span className="mono" style={{ fontSize: 12, color: 'var(--muted)' }}>{rules.length} configured</span>
                </div>
                <div className="plate-body" style={{ borderBottom: '1px solid var(--line)' }}>
                    <form onSubmit={handleAddRule} className="form-grid">
                        <div className="field">
                            <label htmlFor="r-name">Rule name</label>
                            <input id="r-name" className="input" placeholder="High CPU" value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })} required />
                        </div>
                        <div className="field">
                            <label htmlFor="r-metric">Metric</label>
                            <select id="r-metric" className="select" value={form.metric}
                                onChange={(e) => setForm({ ...form, metric: e.target.value })}>
                                <option value="cpu">cpu</option>
                                <option value="mem">mem</option>
                                <option value="swap">swap</option>
                                <option value="load1">load1</option>
                                <option value="disk.*">disk.* (all mounts)</option>
                                <option value="offline">offline</option>
                            </select>
                        </div>
                        {form.metric !== 'offline' && (
                            <>
                                <div className="field">
                                    <label htmlFor="r-op">Condition</label>
                                    <select id="r-op" className="select" value={form.operator}
                                        onChange={(e) => setForm({ ...form, operator: e.target.value })}>
                                        <option value=">">&gt;</option>
                                        <option value=">=">&gt;=</option>
                                        <option value="<">&lt;</option>
                                        <option value="<=">&lt;=</option>
                                    </select>
                                </div>
                                <div className="field">
                                    <label htmlFor="r-thr">Threshold</label>
                                    <input id="r-thr" type="number" step="any" className="input" value={form.threshold}
                                        onChange={(e) => setForm({ ...form, threshold: e.target.value })} required />
                                </div>
                                <div className="field">
                                    <label htmlFor="r-rec">Recover at</label>
                                    <input id="r-rec" type="number" step="any" className="input" placeholder="Optional"
                                        value={form.recover_threshold} onChange={(e) => setForm({ ...form, recover_threshold: e.target.value })} />
                                </div>
                            </>
                        )}
                        <div className="field">
                            <label htmlFor="r-for">Sustained (s)</label>
                            <input id="r-for" type="number" min="0" className="input" value={form.for_seconds}
                                onChange={(e) => setForm({ ...form, for_seconds: e.target.value })} />
                        </div>
                        <div className="field">
                            <label htmlFor="r-cool">Cooldown (s)</label>
                            <input id="r-cool" type="number" min="0" className="input" value={form.cooldown_seconds}
                                onChange={(e) => setForm({ ...form, cooldown_seconds: e.target.value })} />
                        </div>
                        <div className="field">
                            <label htmlFor="r-sev">Severity</label>
                            <select id="r-sev" className="select" value={form.severity}
                                onChange={(e) => setForm({ ...form, severity: e.target.value })}>
                                <option value="info">Info</option>
                                <option value="warning">Warning</option>
                                <option value="critical">Critical</option>
                            </select>
                        </div>
                        <button type="submit" className="btn btn-primary" disabled={saving}>
                            {saving ? 'Saving...' : 'Save rule'}
                        </button>
                    </form>
                </div>

                {rules.length > 0 && (
                    <div className="table-wrap">
                        <table className="ledger">
                            <thead>
                                <tr>
                                    <th>Rule</th>
                                    <th>Condition</th>
                                    <th className="num">Sustained</th>
                                    <th className="num">Cooldown</th>
                                    <th>Severity</th>
                                    <th>State</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rules.map((r) => (
                                    <tr key={r.id}>
                                        <td>{r.name}</td>
                                        <td className="mono">
                                            {r.metric === 'offline'
                                                ? 'offline'
                                                : `${r.metric} ${r.operator} ${r.threshold}${r.recover_threshold !== null ? ` (recover ${r.recover_threshold})` : ''}`}
                                        </td>
                                        <td className="num">{r.for_seconds}s</td>
                                        <td className="num">{r.cooldown_seconds}s</td>
                                        <td><span className={`tag tag-${r.severity}`}>{r.severity}</span></td>
                                        <td><span className={`tag ${r.enabled ? 'tag-online' : ''}`}>{r.enabled ? 'Enabled' : 'Disabled'}</span></td>
                                        <td>
                                            <div className="controls">
                                                <button type="button" className="btn btn-sm" onClick={() => toggleRule(r)}>
                                                    {r.enabled ? 'Disable' : 'Enable'}
                                                </button>
                                                <button type="button" className="btn btn-sm btn-danger" onClick={() => deleteRule(r)}>Delete</button>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </div>
    );
}
