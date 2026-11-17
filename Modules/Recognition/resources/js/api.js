import { api } from '@/lib/http';

/**
 * Calls to the recognition API at a unit. The server checks every access
 * again (permission at the unit, the module on); these only shape requests.
 */
export function recognitionApi(organizationId) {
    const base = `/api/organizations/${organizationId}/recognition`;

    return {
        setup: () => api(`${base}/setup`),

        types: () => api(`${base}/types`),
        createType: (body) => api(`${base}/types`, { method: 'POST', body }),
        updateType: (id, body) => api(`${base}/types/${id}`, { method: 'PATCH', body }),
        addDefaults: () => api(`${base}/types/defaults`, { method: 'POST', body: {} }),

        awards: (query) => api(`${base}/awards`, { query }),
        award: (id) => api(`${base}/awards/${id}`),
        report: (query) => api(`${base}/awards/report`, { query }),
        people: (type, q) => api(`${base}/people`, { query: { type, q } }),
        give: (body) => api(`${base}/awards`, { method: 'POST', body }),
        update: (id, body) => api(`${base}/awards/${id}`, { method: 'PATCH', body }),
        approve: (id, note) => api(`${base}/awards/${id}/approve`, { method: 'POST', body: { note: note || null } }),
        reject: (id, note) => api(`${base}/awards/${id}/reject`, { method: 'POST', body: { note } }),
        cancel: (id, reason) => api(`${base}/awards/${id}/cancel`, { method: 'POST', body: { reason } }),
        web: (id, body) => api(`${base}/awards/${id}/web`, { method: 'POST', body }),
    };
}

/** The portal: a person's own awards (or, with a record, a parent's child's) and their consent for the website. */
export const portalAwardsApi = {
    view: (record) => api('/api/portal/awards', { query: record ? { record } : {} }),
    consent: (id, body) => api(`/api/portal/awards/${id}/consent`, { method: 'POST', body }),
};
