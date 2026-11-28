import { api } from '@/lib/http';

/**
 * Calls to the no-code apps API at a unit (its company is used). The server
 * checks every access again (permission, the module on, the app offered).
 */
export function nocodeApi(organizationId) {
    const base = `/api/organizations/${organizationId}/nocode`;

    return {
        apps: () => api(`${base}/apps`),
        install: (key) => api(`${base}/installs`, { method: 'POST', body: { key } }),
        upgrade: (id, version) => api(`${base}/installs/${id}/upgrade`, { method: 'POST', body: { base_version: version } }),
        switchTo: (id, on, version) => api(`${base}/installs/${id}/switch`, { method: 'POST', body: { on, base_version: version } }),
    };
}
