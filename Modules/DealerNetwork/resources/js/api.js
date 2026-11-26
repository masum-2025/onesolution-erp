import { api } from '@/lib/http';

/**
 * Calls to the Dealer network API at a unit. The server checks every access
 * again (permission at the dealer's unit, the territories the person looks
 * after, module on); these only shape the requests.
 */
export function dealerApi(organizationId) {
    const base = `/api/organizations/${organizationId}/dealer-network`;

    return {
        lookups: () => api(`${base}/lookups`),
        setup: () => api(`${base}/setup`),
        presets: () => api(`${base}/presets`),
        applyPreset: (key) => api(`${base}/presets/${key}/apply`, { method: 'POST' }),
        createItem: (kind, body) => api(`${base}/setup/${kind}`, { method: 'POST', body }),
        updateItem: (kind, id, body) => api(`${base}/setup/${kind}/${id}`, { method: 'PATCH', body }),
        removeLevel: (id, body) => api(`${base}/setup/levels/${id}`, { method: 'DELETE', body }),

        territories: () => api(`${base}/territories`),
        createTerritory: (body) => api(`${base}/territories`, { method: 'POST', body }),
        updateTerritory: (id, body) => api(`${base}/territories/${id}`, { method: 'PATCH', body }),
        assignments: (query = {}) => api(`${base}/assignments`, { query }),
        assign: (body) => api(`${base}/assignments`, { method: 'POST', body }),
        unassign: (id) => api(`${base}/assignments/${id}`, { method: 'DELETE' }),

        dealers: (query = {}) => api(`${base}/dealers`, { query }),
        dealer: (id) => api(`${base}/dealers/${id}`),
        createDealer: (body) => api(`${base}/dealers`, { method: 'POST', body }),
        updateDealer: (id, body) => api(`${base}/dealers/${id}`, { method: 'PATCH', body }),
        dealerStep: (id, step, body) => api(`${base}/dealers/${id}/${step}`, { method: 'POST', body }),
        uploadFile: (id, file, kind, title) => {
            const body = new FormData();
            body.append('file', file);
            body.append('kind', kind);
            if (title) body.append('title', title);
            return api(`${base}/dealers/${id}/files`, { method: 'POST', body });
        },
        removeFile: (id, fileId) => api(`${base}/dealers/${id}/files/${fileId}`, { method: 'DELETE' }),
        fileLink: (id, fileId) => api(`${base}/dealers/${id}/files/${fileId}/link`),
    };
}
