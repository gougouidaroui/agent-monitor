import React, { useEffect, useState } from 'react';
import { api } from './api';
import AlertsView from './components/AlertsView';
import EnrollmentView from './components/EnrollmentView';
import FleetView from './components/FleetView';

export default function App() {
    const [tab, setTab] = useState('fleet');
    const [fleet, setFleet] = useState(null);
    const [lastSync, setLastSync] = useState('');
    const [apiError, setApiError] = useState('');

    async function loadFleet() {
        try {
            const res = await api('/api/ui/agents');
            setFleet(res);
            setLastSync(new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }));
            setApiError('');
        } catch (e) {
            setApiError(e.message);
        }
    }

    useEffect(() => {
        loadFleet();
        const t = setInterval(loadFleet, 10000);
        return () => clearInterval(t);
    }, []);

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
                        <span className={`dot ${apiError ? 'dot-offline' : 'dot-online'}`} aria-hidden="true" />
                        <span>{apiError ? 'Server unreachable' : 'Polling every 10s'}</span>
                    </div>
                    {lastSync && <div className="mono">Synced {lastSync}</div>}
                </div>
            </aside>

            <main className="stage">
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
            </main>
        </div>
    );
}
