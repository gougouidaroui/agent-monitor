export async function api(path, options = {}) {
    const res = await fetch(path, {
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(options.headers || {}),
        },
        ...options,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        throw new Error(data.message || `Request failed (${res.status})`);
    }
    return data;
}

export function formatAgo(iso) {
    if (!iso) return 'Never';
    const diff = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 1000));
    if (diff < 60) return `${diff}s ago`;
    if (diff < 3600) return `${Math.floor(diff / 60)}m ago`;
    if (diff < 86400) return `${Math.floor(diff / 3600)}h ago`;
    return `${Math.floor(diff / 86400)}d ago`;
}

export function formatPct(v) {
    if (v === null || v === undefined || Number.isNaN(Number(v))) return '—';
    return `${Number(v).toFixed(1)}%`;
}

export function maxDisk(metrics) {
    if (!metrics) return null;
    let best = null;
    for (const [k, v] of Object.entries(metrics)) {
        if (k.startsWith('disk.') && typeof v === 'number') {
            best = best === null ? v : Math.max(best, v);
        }
    }
    return best;
}

export function meterTone(pct) {
    if (pct === null || pct === undefined) return '';
    if (pct >= 90) return 'is-fault';
    if (pct >= 75) return 'is-warn';
    return '';
}
