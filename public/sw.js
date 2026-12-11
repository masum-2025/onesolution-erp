/*
 * Service worker (Phase 7-2): lets the app open without a connection.
 *
 * It keeps ONLY the app itself: the page shell and the built files under
 * /build (hashed, never change), fonts and brand images. It never keeps API
 * answers, session routes or anything personal: data offline lives in the
 * encrypted store (resources/js/lib/offline), not here.
 *
 *  - page loads: network first, the last shell when offline;
 *  - /build/*: cache first (a new release has new file names);
 *  - /build/version.json (which release is out): always the network;
 *  - everything else: straight to the network.
 *
 * It is registered as /sw.js?v=<build id>: each release has its own file
 * cache, and the old one is dropped when the new worker takes over, so
 * old builds do not pile up in the browser.
 */
const VERSION = new URL(self.location.href).searchParams.get('v') || 'dev';
const SHELL_CACHE = 'os-shell-v1';
const ASSET_CACHE = `os-assets-${VERSION}`;
const NEVER = [/^\/api\//, /^\/session\//, /^\/sanctum\//, /^\/payments\//, /^\/exports\//, /^\/internal\//];
// The folder the app lives in (SUBDIR-1): "" at a domain's root, "/erp" in a folder. Paths below are inside it.
const BASE = new URL(self.registration.scope).pathname.replace(/\/+$/, '');
const SHELL = `${BASE}/`;
const inApp = (pathname) => (BASE === '' ? pathname : pathname.startsWith(`${BASE}/`) ? pathname.slice(BASE.length) : null);

self.addEventListener('install', (event) => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => ![SHELL_CACHE, ASSET_CACHE].includes(key)).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    const path = inApp(url.pathname);

    if (request.method !== 'GET' || url.origin !== self.location.origin || path === null || NEVER.some((pattern) => pattern.test(path))) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request)
                .then((response) => {
                    // Only the app's own page opens offline (never the website, a demo or a school's site).
                    if (response.ok && response.headers.get('X-App-Shell') === '1') {
                        const copy = response.clone();
                        caches.open(SHELL_CACHE).then((cache) => cache.put(SHELL, copy));
                    }
                    return response;
                })
                .catch(() => caches.open(SHELL_CACHE).then((cache) => cache.match(SHELL)).then((cached) => cached ?? Response.error())),
        );
        return;
    }

    if (path === '/build/version.json') {
        return;
    }

    if (path.startsWith('/build/') || path.startsWith('/fonts/') || path.startsWith('/brand/')) {
        event.respondWith(
            caches.open(ASSET_CACHE).then((cache) =>
                cache.match(request).then(
                    (cached) =>
                        cached ??
                        fetch(request).then((response) => {
                            if (response.ok) cache.put(request, response.clone());
                            return response;
                        }),
                ),
            ),
        );
    }
});
