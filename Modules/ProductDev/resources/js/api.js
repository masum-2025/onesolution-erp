import { api } from '@/lib/http';

/**
 * Calls to the Product development API at a unit. The server checks every
 * access again (permission at the record's unit, module on); these only
 * shape the requests.
 */
export function productDevApi(organizationId) {
    const base = `/api/organizations/${organizationId}/product-dev`;

    return {
        lookups: (query = {}) => api(`${base}/lookups`, { query }),
        setup: () => api(`${base}/setup`),
        presets: () => api(`${base}/presets`),
        applyPreset: (key) => api(`${base}/presets/${key}/apply`, { method: 'POST' }),
        createSampleType: (body) => api(`${base}/sample-types`, { method: 'POST', body }),
        updateSampleType: (id, body) => api(`${base}/sample-types/${id}`, { method: 'PATCH', body }),
        createComponent: (body) => api(`${base}/cost-components`, { method: 'POST', body }),
        updateComponent: (id, body) => api(`${base}/cost-components/${id}`, { method: 'PATCH', body }),

        techPacks: (styleId) => api(`${base}/styles/${styleId}/tech-packs`),
        createTechPack: (styleId, body) => api(`${base}/styles/${styleId}/tech-packs`, { method: 'POST', body }),
        updateTechPack: (id, body) => api(`${base}/tech-packs/${id}`, { method: 'PATCH', body }),
        releaseTechPack: (id, body) => api(`${base}/tech-packs/${id}/release`, { method: 'POST', body }),
        uploadFile: (id, file, kind, title) => {
            const body = new FormData();
            body.append('file', file);
            body.append('kind', kind);
            if (title) body.append('title', title);
            return api(`${base}/tech-packs/${id}/files`, { method: 'POST', body });
        },
        removeFile: (id, fileId) => api(`${base}/tech-packs/${id}/files/${fileId}`, { method: 'DELETE' }),
        fileLink: (id, fileId) => api(`${base}/tech-packs/${id}/files/${fileId}/link`),

        samples: (query = {}) => api(`${base}/samples`, { query }),
        due: (query = {}) => api(`${base}/samples/due`, { query }),
        sample: (id) => api(`${base}/samples/${id}`),
        createSample: (body) => api(`${base}/samples`, { method: 'POST', body }),
        updateSample: (id, body) => api(`${base}/samples/${id}`, { method: 'PATCH', body }),
        sampleStep: (id, step, body) => api(`${base}/samples/${id}/${step}`, { method: 'POST', body }),

        costSheets: (query = {}) => api(`${base}/cost-sheets`, { query }),
        styleCostSheets: (styleId) => api(`${base}/styles/${styleId}/cost-sheets`),
        costSheet: (id) => api(`${base}/cost-sheets/${id}`),
        createCostSheet: (styleId, body) => api(`${base}/styles/${styleId}/cost-sheets`, { method: 'POST', body }),
        updateCostSheet: (id, body) => api(`${base}/cost-sheets/${id}`, { method: 'PATCH', body }),
        costSheetStep: (id, step, body) => api(`${base}/cost-sheets/${id}/${step}`, { method: 'POST', body }),

        orders: (query = {}) => api(`${base}/orders`, { query }),
        costing: (orderId) => api(`${base}/orders/${orderId}/costing`),
    };
}
