import { api } from '@/lib/http';

/**
 * Calls to the Merchandising API at a unit. The server checks every access
 * again (permission at the record's unit, module on); these only shape the
 * requests.
 */
export function merchandisingApi(organizationId) {
    const base = `/api/organizations/${organizationId}/merchandising`;

    return {
        lookups: (query = {}) => api(`${base}/lookups`, { query }),

        inquiries: (query = {}) => api(`${base}/inquiries`, { query }),
        inquiry: (id) => api(`${base}/inquiries/${id}`),
        createInquiry: (body) => api(`${base}/inquiries`, { method: 'POST', body }),
        updateInquiry: (id, body) => api(`${base}/inquiries/${id}`, { method: 'PATCH', body }),
        inquiryStep: (id, step, body) => api(`${base}/inquiries/${id}/${step}`, { method: 'POST', body }),

        quote: (inquiryId, body) => api(`${base}/inquiries/${inquiryId}/quotations`, { method: 'POST', body }),
        updateQuotation: (id, body) => api(`${base}/quotations/${id}`, { method: 'PATCH', body }),
        quotationStep: (id, step, body) => api(`${base}/quotations/${id}/${step}`, { method: 'POST', body }),
        convert: (id, body) => api(`${base}/quotations/${id}/convert`, { method: 'POST', body }),

        orders: (query = {}) => api(`${base}/orders`, { query }),
        order: (id) => api(`${base}/orders/${id}`),
        amend: (orderId, body) => api(`${base}/orders/${orderId}/amendments`, { method: 'POST', body }),
        amendmentStep: (id, step, body) => api(`${base}/amendments/${id}/${step}`, { method: 'POST', body }),
        plan: (orderId, body) => api(`${base}/orders/${orderId}/tna`, { method: 'POST', body }),
        replan: (orderId, body) => api(`${base}/orders/${orderId}/tna/replan`, { method: 'POST', body }),
        book: (orderId, body) => api(`${base}/orders/${orderId}/book-materials`, { method: 'POST', body }),

        due: (query = {}) => api(`${base}/tna/due`, { query }),
        updateTask: (id, body) => api(`${base}/tna-tasks/${id}`, { method: 'PATCH', body }),
        templates: () => api(`${base}/tna-templates`),
        createTemplate: (body) => api(`${base}/tna-templates`, { method: 'POST', body }),
        updateTemplate: (id, body) => api(`${base}/tna-templates/${id}`, { method: 'PATCH', body }),
        presets: () => api(`${base}/tna-templates/presets`),
        applyPreset: (key) => api(`${base}/tna-templates/presets/${key}/apply`, { method: 'POST' }),
    };
}
