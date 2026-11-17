import { api } from '@/lib/http';

/**
 * Calls to the fixed assets API at a unit. The server checks every access
 * again (permission at the unit, the module on); these only shape requests.
 */
export function assetsApi(organizationId) {
    const base = `/api/organizations/${organizationId}/fixed-assets`;

    return {
        setup: () => api(`${base}/setup`),
        summary: () => api(`${base}/reports/summary`),

        categories: () => api(`${base}/categories`),
        createCategory: (body) => api(`${base}/categories`, { method: 'POST', body }),
        updateCategory: (id, body) => api(`${base}/categories/${id}`, { method: 'PATCH', body }),
        addDefaults: () => api(`${base}/categories/defaults`, { method: 'POST', body: {} }),

        assets: (query) => api(`${base}/assets`, { query }),
        asset: (id) => api(`${base}/assets/${id}`),
        lookup: (tag) => api(`${base}/assets/lookup`, { query: { tag } }),
        labels: (ids) => api(`${base}/assets/labels`, { query: { ids: ids.join(',') } }),
        createAsset: (body) => api(`${base}/assets`, { method: 'POST', body }),
        updateAsset: (id, body) => api(`${base}/assets/${id}`, { method: 'PATCH', body }),
        removeAsset: (id) => api(`${base}/assets/${id}`, { method: 'DELETE' }),
        setDocument: (id, file) => {
            const form = new FormData();
            form.append('document', file);
            return api(`${base}/assets/${id}/document`, { method: 'POST', body: form });
        },
        removeDocument: (id) => api(`${base}/assets/${id}/document`, { method: 'DELETE' }),
        documentLink: (id) => api(`${base}/assets/${id}/document`),

        handovers: (query) => api(`${base}/handovers`, { query }),
        holders: (type, q) => api(`${base}/holders`, { query: { type, q } }),
        assign: (id, body) => api(`${base}/assets/${id}/assign`, { method: 'POST', body }),
        receive: (id, body) => api(`${base}/assets/${id}/return`, { method: 'POST', body }),
        move: (id, body) => api(`${base}/assets/${id}/move`, { method: 'POST', body }),
        maintain: (id, body) => api(`${base}/assets/${id}/maintenance`, { method: 'POST', body }),

        runs: () => api(`${base}/depreciation`),
        preview: (period) => api(`${base}/depreciation/preview`, { query: { period } }),
        post: (period) => api(`${base}/depreciation`, { method: 'POST', body: { period } }),

        disposals: (query) => api(`${base}/disposals`, { query }),
        dispose: (id, body) => api(`${base}/assets/${id}/disposals`, { method: 'POST', body }),
        approve: (id, note) => api(`${base}/disposals/${id}/approve`, { method: 'POST', body: { note: note || null } }),
        reject: (id, note) => api(`${base}/disposals/${id}/reject`, { method: 'POST', body: { note } }),
    };
}

/** The portal: what is lent to a student (or, with a record, to a parent's child). */
export const portalAssetsApi = {
    view: (record) => api('/api/portal/fixed-assets', { query: record ? { record } : {} }),
};
