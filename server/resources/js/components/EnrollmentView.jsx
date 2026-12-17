import React, { useEffect, useState } from 'react';
import { api, formatUntil } from '../api';

export default function EnrollmentView() {
    const [data, setData] = useState(null);
    const [label, setLabel] = useState('');
    const [hours, setHours] = useState('24');
    const [maxUses, setMaxUses] = useState('10');
    const [issuedToken, setIssuedToken] = useState('');
    const [error, setError] = useState('');

    async function load() {
        try {
            setData(await api('/api/ui/enrollment'));
            setError('');
        } catch (e) {
            setError(e.message);
        }
    }

    useEffect(() => {
        load();
    }, []);

    async function handleIssue(e) {
        e.preventDefault();
        setError('');
        try {
            const res = await api('/api/ui/enrollment/tokens', {
                method: 'POST',
                body: JSON.stringify({
                    label: label.trim() || null,
                    hours: Number(hours || 0),
                    max_uses: maxUses === '' ? null : Number(maxUses),
                }),
            });
            setIssuedToken(res.token);
            setLabel('');
            await load();
        } catch (err) {
            setError(err.message);
        }
    }

    async function revokeToken(id) {
        try {
            await api(`/api/ui/enrollment/tokens/${id}/revoke`, { method: 'POST' });
            await load();
        } catch (err) {
            setError(err.message);
        }
    }

    const origin = window.location.origin;
    const ca = data?.ca || { initialized: false };

    return (
        <div className="stack">
            <div className="page-head" style={{ marginBottom: 0 }}>
                <div>
                    <h1 className="page-title">Enrollment and certificates</h1>
                    <p className="page-note">Issue scoped enrollment tokens and inspect the private certificate authority.</p>
                </div>
            </div>

            {error && <div className="banner banner-fault">{error}</div>}

            <section className="plate">
                <div className="plate-head">
                    <h2 className="plate-title">Private certificate authority</h2>
                    <span className={`tag ${ca.initialized ? 'tag-online' : 'tag-warn'}`}>
                        {ca.initialized ? `mTLS mode: ${data?.mtls_mode || 'off'}` : 'Not initialized'}
                    </span>
                </div>
                {ca.initialized ? (
                    <div className="kv-grid" style={{ borderBottom: 0 }}>
                        <div>
                            <div className="kv-label">Subject</div>
                            <div className="kv-value">{ca.subject}</div>
                        </div>
                        <div>
                            <div className="kv-label">Expires</div>
                            <div className="kv-value">{ca.expires_at?.slice(0, 10)}</div>
                        </div>
                        <div>
                            <div className="kv-label">Agent certificates</div>
                            <div className="kv-value">{ca.active_certs} active, {ca.revoked_certs} revoked</div>
                        </div>
                        <div>
                            <div className="kv-label">SHA-256 fingerprint</div>
                            <div className="kv-value">{ca.fingerprint?.slice(0, 24)}...</div>
                        </div>
                    </div>
                ) : (
                    <div className="empty-state">
                        <strong>Private CA has not been initialized</strong>
                        Run <span className="mono">php artisan lanmon:ca init</span> inside <span className="mono">server/</span> to generate the root CA and server certificate.
                    </div>
                )}
            </section>

            <section className="plate">
                <div className="plate-head">
                    <h2 className="plate-title">Issue enrollment token</h2>
                </div>
                <div className="plate-body">
                    <form onSubmit={handleIssue} className="form-grid">
                        <div className="field">
                            <label htmlFor="t-label">Label</label>
                            <input id="t-label" className="input" placeholder="Floor 2 workstations" value={label}
                                onChange={(e) => setLabel(e.target.value)} />
                        </div>
                        <div className="field">
                            <label htmlFor="t-hours">Valid for (hours)</label>
                            <input id="t-hours" type="number" min="0" className="input" value={hours}
                                onChange={(e) => setHours(e.target.value)} />
                        </div>
                        <div className="field">
                            <label htmlFor="t-uses">Max uses</label>
                            <input id="t-uses" type="number" min="1" className="input" placeholder="Unlimited"
                                value={maxUses} onChange={(e) => setMaxUses(e.target.value)} />
                        </div>
                        <button type="submit" className="btn btn-primary">Issue token</button>
                    </form>

                    {issuedToken && (
                        <div style={{ marginTop: 16 }}>
                            <div className="banner banner-ok" style={{ marginBottom: 8 }}>
                                Token created (shown once): <strong className="mono">{issuedToken}</strong>
                            </div>
                            <div style={{ fontSize: 12, color: 'var(--muted)' }}>Linux (systemd):</div>
                            <pre className="code-block">{`sudo ./install.sh --server-url ${origin} --token ${issuedToken} --ca-file ca.crt`}</pre>
                            <div style={{ fontSize: 12, color: 'var(--muted)', marginTop: 8 }}>Windows (PowerShell as Administrator):</div>
                            <pre className="code-block">{`.\\install.ps1 -ServerUrl "${origin}" -Token "${issuedToken}" -CaFile ".\\ca.crt"`}</pre>
                        </div>
                    )}
                </div>
            </section>

            <section className="plate">
                <div className="plate-head">
                    <h2 className="plate-title">Recent tokens</h2>
                </div>
                {(data?.tokens || []).length === 0 ? (
                    <div className="empty-state">
                        <strong>No enrollment tokens issued</strong>
                        Create a token above to enroll Linux or Windows hosts.
                    </div>
                ) : (
                    <div className="table-wrap">
                        <table className="ledger">
                            <thead>
                                <tr>
                                    <th>Label</th>
                                    <th className="num">Uses</th>
                                    <th className="num">Expires</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {data.tokens.map((t) => {
                                    const expired = t.expires_at && new Date(t.expires_at) < new Date();
                                    const exhausted = t.max_uses !== null && t.uses >= t.max_uses;
                                    const active = !t.revoked_at && !expired && !exhausted;
                                    return (
                                        <tr key={t.id}>
                                            <td>{t.label || `Token #${t.id}`}</td>
                                            <td className="num">{t.uses}{t.max_uses ? `/${t.max_uses}` : ''}</td>
                                            <td className="num">{t.expires_at ? formatUntil(t.expires_at) : 'Never'}</td>
                                            <td>
                                                <span className={`tag ${active ? 'tag-online' : 'tag-offline'}`}>
                                                    {t.revoked_at ? 'Revoked' : expired ? 'Expired' : exhausted ? 'Used up' : 'Active'}
                                                </span>
                                            </td>
                                            <td>
                                                {active && (
                                                    <button type="button" className="btn btn-sm btn-danger" onClick={() => revokeToken(t.id)}>
                                                        Revoke
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </div>
    );
}
