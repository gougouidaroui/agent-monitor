import React, { useEffect, useState } from 'react';
import { api, getUiToken, setUiToken } from './api';
import AlertsView from './components/AlertsView';
import EnrollmentView from './components/EnrollmentView';
import FleetView from './components/FleetView';

export default function App() {
    const [tab, setTab] = useState('fleet');
    const [fleet, setFleet] = useState(null);
    const [lastSync, setLastSync] = useState('');
    const [apiError, setApiError] = useState('');
    const [authRequired, setAuthRequired] = useState(false);
    const [tokenInput, setTokenInput] = useState('');
    const [hasToken, setHasToken] = useState(() => Boolean(getUiToken()));

    async function loadFleet() {
        try {
            const res = await api('/api/ui/agents');
            setFleet(res);
            setLastSync(new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }));
            setAuthRequired(false);
            setApiError('');
        } catch (e) {
            if (e.status === 401) {
                setAuthRequired(true);
                setApiError(getUiToken() ? 'Invalid UI token.' : '');
            } else {
                setAuthRequired(false);
                setApiError(e.message);
            }
        }
    }

    function saveToken(e) {
        e.preventDefault();
        setUiToken(tokenInput);
        setHasToken(Boolean(getUiToken()));
        setTokenInput('');
        loadFleet();
    }

    function clearToken() {
        setUiToken('');
        setHasToken(false);
        setFleet(null);
        loadFleet();
    }

    useEffect(() => {
        loadFleet();
    }, []);

    useEffect(() => {
        if (authRequired) return undefined;
        const t = setInterval(loadFleet, 10000);
        return () => clearInterval(t);
    }, [authRequired]);

    const summary = fleet?.summary || { total: 0, online: 0, offline: 0, firing_alerts: 0 };

    return (
        <div className="shell">
            <aside className="rail">
                <div>
                    <div className="brand">
                        <div className="brand-mark" aria-hidden="true"><span /></div>
                        <div>
                            <div className="brand-title">LanMon</div>
                            <span className="brand-sub">LAN supervision</span>
                        </div>
                    </div>

                    <nav className="nav" aria-label="Primary">
                        <button type="button" className="nav-item" aria-current={tab === 'fleet' ? 'page' : undefined} onClick={() => setTab('fleet')}>
                            <span>Fleet</span>
                            <span className="nav-count">{summary.total}</span>
                        </button>
                        <button type="button" className="nav-item" aria-current={tab === 'alerts' ? 'page' : undefined} onClick={() => setTab('alerts')}>
                            <span>Alerts</span>
                            <span className={`nav-count ${summary.firing_alerts > 0 ? 'is-fault' : ''}`}>{summary.firing_alerts}</span>
                        </button>
                        <button type="button" className="nav-item" aria-current={tab === 'enrollment' ? 'page' : undefined} onClick={() => setTab('enrollment')}>
                            <span>Enrollment</span>
                        </button>
                    </nav>
                </div>

                <div className="rail-foot">
                    <div className="poll-row">
                        <span className={`dot ${authRequired ? 'dot-warn' : apiError ? 'dot-offline' : 'dot-online'}`} aria-hidden="true" />
                        <span>{authRequired ? 'Auth required' : apiError ? 'Server unreachable' : 'Polling every 10s'}</span>
                    </div>
                    {lastSync && <div className="mono">Synced {lastSync}</div>}
                    {hasToken && (
                        <button type="button" className="btn btn-sm" onClick={clearToken}>
                            Clear token
                        </button>
                    )}
                </div>
            </aside>

            <main className="stage">
                {authRequired ? (
                    <section className="plate" style={{ maxWidth: 420 }}>
                        <div className="plate-head">
                            <h1 className="plate-title">UI token required</h1>
                        </div>
                        <div className="plate-body">
                            {apiError && <div className="banner banner-fault">{apiError}</div>}
                            <p className="page-note" style={{ marginBottom: 12 }}>
                                Enter the server&apos;s <span className="mono">LANMON_UI_TOKEN</span> to access the console.
                            </p>
                            <form className="controls" onSubmit={saveToken}>
                                <input
                                    type="password"
                                    className="input"
                                    style={{ flex: 1 }}
                                    value={tokenInput}
                                    onChange={(e) => setTokenInput(e.target.value)}
                                    placeholder="LANMON_UI_TOKEN"
                                    autoComplete="current-password"
                                    required
                                />
                                <button type="submit" className="btn btn-primary">Unlock</button>
                            </form>
                        </div>
                    </section>
                ) : (
                    <>
                        {apiError && (
                            <div className="banner banner-fault">
                                Could not reach the LanMon server: {apiError}
                            </div>
                        )}

                        {tab === 'fleet' && (
                            <FleetView
                                data={fleet}
                                onRefresh={loadFleet}
                                onGoEnroll={() => setTab('enrollment')}
                            />
                        )}
                        {tab === 'alerts' && <AlertsView onCountChange={loadFleet} />}
                        {tab === 'enrollment' && <EnrollmentView />}
                    </>
                )}
            </main>
        </div>
    );
}
