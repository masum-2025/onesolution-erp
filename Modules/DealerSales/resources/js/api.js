import { api } from '@/lib/http';

/**
 * Calls to the Dealer sales API at a unit (and the Dealer network lists it
 * needs: dealers, tiers, territories). The server checks every access again
 * (permission at the record's unit, the territories the person looks after,
 * modules on); these only shape the requests.
 */
export function dealerSalesApi(organizationId) {
    const base = `/api/organizations/${organizationId}/dealer-sales`;
    const network = `/api/organizations/${organizationId}/dealer-network`;

    return {
        lookups: () => api(`${base}/lookups`),
        networkLookups: () => api(`${network}/lookups`),
        dealers: (query = {}) => api(`${network}/dealers`, { query }),
        items: (q = '') => api(`${base}/items`, { query: q ? { q } : {} }),

        priceLists: (query = {}) => api(`${base}/price-lists`, { query }),
        priceList: (id) => api(`${base}/price-lists/${id}`),
        createPriceList: (body) => api(`${base}/price-lists`, { method: 'POST', body }),
        updatePriceList: (id, body) => api(`${base}/price-lists/${id}`, { method: 'PATCH', body }),
        priceListStep: (id, step, body) => api(`${base}/price-lists/${id}/${step}`, { method: 'POST', body }),

        creditRequests: (query = {}) => api(`${base}/credit-requests`, { query }),
        creditRequestStep: (id, step, body) => api(`${base}/credit-requests/${id}/${step}`, { method: 'POST', body }),

        credit: (dealerId) => api(`${base}/dealers/${dealerId}/credit`),
        requestCredit: (dealerId, body) => api(`${base}/dealers/${dealerId}/credit-requests`, { method: 'POST', body }),
        prices: (dealerId, query = {}) => api(`${base}/dealers/${dealerId}/prices`, { query }),
        deposits: (dealerId) => api(`${base}/dealers/${dealerId}/deposits`),
        recordDeposit: (dealerId, body) => api(`${base}/dealers/${dealerId}/deposits`, { method: 'POST', body }),
        reverseDeposit: (dealerId, depositId, body) => api(`${base}/dealers/${dealerId}/deposits/${depositId}/reverse`, { method: 'POST', body }),

        // DL-2: primary orders, deliveries, returns and damage claims, suggested order.
        orders: (query = {}) => api(`${base}/orders`, { query }),
        order: (id) => api(`${base}/orders/${id}`),
        createOrder: (body) => api(`${base}/orders`, { method: 'POST', body }),
        updateOrder: (id, body) => api(`${base}/orders/${id}`, { method: 'PATCH', body }),
        orderStep: (id, step, body) => api(`${base}/orders/${id}/${step}`, { method: 'POST', body }),
        deliver: (id, body) => api(`${base}/orders/${id}/deliveries`, { method: 'POST', body }),
        suggested: (dealerId) => api(`${base}/dealers/${dealerId}/suggested-order`),
        delivery: (id) => api(`${base}/deliveries/${id}`),
        returns: (query = {}) => api(`${base}/returns`, { query }),
        salesReturn: (id) => api(`${base}/returns/${id}`),
        createReturn: (deliveryId, body) => api(`${base}/deliveries/${deliveryId}/returns`, { method: 'POST', body }),
        returnStep: (id, step, body) => api(`${base}/returns/${id}/${step}`, { method: 'POST', body }),

        // DL-3: collections and the cheque life-cycle, ledger, ageing, DSO, health scores.
        collections: (query = {}) => api(`${base}/collections`, { query }),
        collection: (id) => api(`${base}/collections/${id}`),
        recordCollection: (body) => api(`${base}/collections`, { method: 'POST', body }),
        collectionStep: (id, step, body) => api(`${base}/collections/${id}/${step}`, { method: 'POST', body }),
        addSlip: (id, file) => {
            const body = new FormData();
            body.append('file', file);
            return api(`${base}/collections/${id}/slip`, { method: 'POST', body });
        },
        ledger: (dealerId, query = {}) => api(`${base}/dealers/${dealerId}/ledger`, { query }),
        health: (dealerId) => api(`${base}/dealers/${dealerId}/health`),
        healthList: (query = {}) => api(`${base}/health`, { query }),
        ageing: (query = {}) => api(`${base}/ageing`, { query }),
        dso: (query = {}) => api(`${base}/dso`, { query }),
    };
}

/** A dealer's own prices, credit, deposit and orders in the client's portal (the portal record it is linked to). */
export const portalDealerSalesApi = {
    show: (record) => api('/api/portal/dealer-sales', { query: { record } }),
    orders: (record) => api('/api/portal/dealer-sales/orders', { query: { record } }),
    order: (record, order) => api('/api/portal/dealer-sales/orders', { query: { record, order } }),
    statement: (record, query = {}) => api('/api/portal/dealer-sales/statement', { query: { record, ...query } }),
};
