import { api } from '@/lib/http';

/**
 * Calls to the notices API at a unit. The server checks every access again
 * (permission at the unit, the module on, who the sender may reach); these
 * only shape the requests.
 */
export function noticesApi(organizationId) {
    const base = `/api/organizations/${organizationId}/notices`;

    return {
        setup: (sessionId = null) => api(`${base}/setup`, { query: sessionId ? { session_id: sessionId } : {} }),
        list: (query = {}) => api(base, { query }),
        show: (id) => api(`${base}/${id}`),
        estimate: (id) => api(`${base}/${id}/estimate`),
        recipients: (id, query = {}) => api(`${base}/${id}/recipients`, { query }),
        create: (body) => api(base, { method: 'POST', body }),
        change: (id, body) => api(`${base}/${id}`, { method: 'PATCH', body }),
        remove: (id, version) => api(`${base}/${id}`, { method: 'DELETE', body: { base_version: version } }),
        cancel: (id, version) => api(`${base}/${id}/cancel`, { method: 'POST', body: { base_version: version } }),
        send: (id, version) => api(`${base}/${id}/send`, { method: 'POST', body: { base_version: version } }),
        templates: () => api(`${base}/templates`),
        saveTemplate: (body, id = null) => (id ? api(`${base}/templates/${id}`, { method: 'PATCH', body }) : api(`${base}/templates`, { method: 'POST', body })),
        removeTemplate: (id, version) => api(`${base}/templates/${id}`, { method: 'DELETE', body: { base_version: version } }),
    };
}

/** One's own notice board: staff at /api/notice-board, a client's portal member at /api/portal/notices. */
export function boardApi(portal = false) {
    const base = portal ? '/api/portal/notices' : '/api/notice-board';

    return {
        list: (query = {}) => api(base, { query }),
        unread: () => api(`${base}/unread`),
        read: (recipientId) => api(`${base}/${recipientId}/read`, { method: 'POST' }),
        acknowledge: (recipientId) => api(`${base}/${recipientId}/acknowledge`, { method: 'POST' }),
    };
}
