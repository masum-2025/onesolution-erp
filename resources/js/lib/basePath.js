/**
 * Where the app lives on its host (SUBDIR-1): "" at the root of a domain, or
 * "/erp" when it is installed in a folder (example.com/erp). The server writes
 * it into the page (<meta name="app-base">, from APP_URL / the request's base),
 * so one built copy runs at the root and in any folder without a rebuild.
 */
let cached = null;

export function basePath() {
    if (cached !== null) return cached;
    const meta = typeof document !== 'undefined' ? document.querySelector('meta[name="app-base"]') : null;
    const value = (meta?.getAttribute('content') ?? '').trim().replace(/\/+$/, '');
    // Only a plain path is accepted ("/erp", "/a/b"); anything else means the root.
    cached = /^(\/[A-Za-z0-9._~%-]+)+$/.test(value) ? value : '';
    return cached;
}

/** An address of this app ("/api/me" -> "/erp/api/me"); full addresses (https://…, //host) stay as they are. */
export function appUrl(path) {
    if (typeof path !== 'string' || !path.startsWith('/') || path.startsWith('//')) return path;
    return basePath() + path;
}

/** For tests: read the page again. */
export function resetBasePath() {
    cached = null;
}
