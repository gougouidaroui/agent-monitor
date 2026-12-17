export const UI_TOKEN_KEY = 'lanmon_ui_token';

export function getUiToken() {
    return typeof localStorage !== 'undefined' ? localStorage.getItem(UI_TOKEN_KEY) || '' : '';
}

export function setUiToken(token) {
    if (typeof localStorage === 'undefined') return;
    const clean = token.trim();
    if (clean) localStorage.setItem(UI_TOKEN_KEY, clean);
    else localStorage.removeItem(UI_TOKEN_KEY);
}

export async function api(path, options = {}) {
    const { headers, ...rest } = options;
    const token = getUiToken();
    const res = await fetch(path, {
        ...rest,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
            ...(headers || {}),
        },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        const err = new Error(data.message || `Request failed (${res.status})`);
        err.status = res.status;
        throw err;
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

export function formatUntil(iso) {
    if (!iso) return 'Never';
    const diff = Math.round((new Date(iso).getTime() - Date.now()) / 1000);
    if (diff <= 0) return formatAgo(iso);
    if (diff < 60) return `in ${diff}s`;
    if (diff < 3600) return `in ${Math.floor(diff / 60)}m`;
    if (diff < 86400) return `in ${Math.floor(diff / 3600)}h`;
    return `in ${Math.floor(diff / 86400)}d`;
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
