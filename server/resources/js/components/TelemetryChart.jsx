import React from 'react';
import { maxDisk } from '../api';

function extractValue(point, kind, key) {
    const m = point.metrics || {};
    if (key === 'disk') {
        if (kind === 'hourly') {
            let best = null;
            for (const [k, v] of Object.entries(m)) {
                if (k.startsWith('disk.') && Array.isArray(v)) {
                    best = best === null ? v[1] : Math.max(best, v[1]);
                }
            }
            return best;
        }
        return maxDisk(m);
    }
    const raw = m[key];
    if (kind === 'hourly' && Array.isArray(raw)) return raw[1]; // avg
    return typeof raw === 'number' ? raw : null;
}

function buildSeries(points, kind, key, w, h, padX, padY) {
    const usableW = w - padX * 2;
    const usableH = h - padY * 2;
    const n = points.length;
    if (n === 0) return { path: '', coords: [] };
    const coords = [];
    points.forEach((pt, i) => {
        const val = extractValue(pt, kind, key);
        if (val === null) return;
        const x = padX + (n === 1 ? usableW / 2 : (i / (n - 1)) * usableW);
        const y = padY + usableH - (Math.min(100, Math.max(0, val)) / 100) * usableH;
        coords.push([x, y]);
    });
    const path = coords.length > 1
        ? coords.map(([x, y], idx) => `${idx === 0 ? 'M' : 'L'}${x.toFixed(1)},${y.toFixed(1)}`).join(' ')
        : '';
    return { path, coords };
}

export default function TelemetryChart({ data }) {
    const points = data?.points || [];
    const kind = data?.kind || 'raw';

    if (points.length === 0) {
        return (
            <div className="chart-box">
                <div className="empty-state" style={{ padding: '18px 8px' }}>
                    <strong>No samples in this window</strong>
                    Readings appear here once the agent checks in for this time range.
                </div>
            </div>
        );
    }

    const W = 520;
    const H = 150;
    const padX = 28;
    const padY = 12;

    const cpu = buildSeries(points, kind, 'cpu', W, H, padX, padY);
    const mem = buildSeries(points, kind, 'mem', W, H, padX, padY);
    const disk = buildSeries(points, kind, 'disk', W, H, padX, padY);

    const firstTime = new Date(points[0].ts).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const lastTime = new Date(points[points.length - 1].ts).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    return (
        <div className="chart-box">
            <svg className="chart-svg" viewBox={`0 0 ${W} ${H}`} role="img" aria-label="Host telemetry history">
                {[0, 50, 100].map((tick) => {
                    const y = padY + (H - padY * 2) - (tick / 100) * (H - padY * 2);
                    return (
                        <g key={tick}>
                            <line x1={padX} x2={W - padX} y1={y} y2={y} stroke="#CFD4CE" strokeWidth="1" />
                            <text x={padX - 6} y={y + 3} textAnchor="end" fontSize="10" fill="#58635D" fontFamily="IBM Plex Mono, monospace">
                                {tick}
                            </text>
                        </g>
                    );
                })}
                {disk.path ? <path d={disk.path} fill="none" stroke="#B45309" strokeWidth="1.5" strokeDasharray="3 2" /> : disk.coords.length === 1 && <circle cx={disk.coords[0][0]} cy={disk.coords[0][1]} r="3" fill="#B45309" />}
                {mem.path ? <path d={mem.path} fill="none" stroke="#18201C" strokeWidth="1.5" /> : mem.coords.length === 1 && <circle cx={mem.coords[0][0]} cy={mem.coords[0][1]} r="3" fill="#18201C" />}
                {cpu.path ? <path d={cpu.path} fill="none" stroke="#1A5C4B" strokeWidth="2" /> : cpu.coords.length === 1 && <circle cx={cpu.coords[0][0]} cy={cpu.coords[0][1]} r="3.5" fill="#1A5C4B" />}
                <text x={padX} y={H - 1} fontSize="10" fill="#58635D" fontFamily="IBM Plex Mono, monospace">{firstTime}</text>
                <text x={W - padX} y={H - 1} textAnchor="end" fontSize="10" fill="#58635D" fontFamily="IBM Plex Mono, monospace">{lastTime}</text>
            </svg>
            <div className="chart-legend">
                <span><i className="swatch" style={{ background: '#1A5C4B' }} />CPU</span>
                <span><i className="swatch" style={{ background: '#18201C' }} />Memory</span>
                <span><i className="swatch" style={{ background: '#B45309' }} />Peak disk</span>
                <span className="mono" style={{ marginLeft: 'auto' }}>
                    {points.length} {kind === 'hourly' ? 'hourly rollups' : 'raw samples'}
                </span>
            </div>
        </div>
    );
}
