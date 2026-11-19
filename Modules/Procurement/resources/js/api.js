import { api } from '@/lib/http';

/**
 * Calls to the Procurement API at a unit. The server checks every access
 * again (permission at the record's unit, module on); these only shape the
 * requests.
 */
export function procurementApi(organizationId) {
    const base = `/api/organizations/${organizationId}/procurement`;

    return {
        lookups: () => api(`${base}/lookups`),
        pending: () => api(`${base}/pending`),

        list: (kind, query = {}) => api(`${base}/${kind}`, { query }),
        get: (kind, id) => api(`${base}/${kind}/${id}`),
        create: (kind, body) => api(`${base}/${kind}`, { method: 'POST', body }),
        update: (kind, id, body) => api(`${base}/${kind}/${id}`, { method: 'PATCH', body }),
        step: (kind, id, step, body) => api(`${base}/${kind}/${id}/${step}`, { method: 'POST', body }),

        saveQuote: (rfqId, body) => api(`${base}/rfqs/${rfqId}/quotes`, { method: 'POST', body }),
        compare: (rfqId) => api(`${base}/rfqs/${rfqId}/compare`),
        receive: (orderId, body) => api(`${base}/orders/${orderId}/receive`, { method: 'POST', body }),
        bill: (receiptId, body) => api(`${base}/receipts/${receiptId}/bill`, { method: 'POST', body }),

        suppliers: (query = {}) => api(`${base}/suppliers`, { query }),
        saveSupplier: (partyId, body) => api(`${base}/suppliers/${partyId}`, { method: 'PATCH', body }),
    };
}
