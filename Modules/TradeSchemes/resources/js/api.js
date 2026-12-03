import { api } from '@/lib/http';

/**
 * Calls to the Trade schemes API at a unit. The server checks every access
 * again (permission at the record's unit, the dealers the person looks
 * after, modules on, maker-checker); these only shape the requests.
 */
export function tradeSchemesApi(organizationId) {
    const base = `/api/organizations/${organizationId}/trade-schemes`;

    return {
        lookups: () => api(`${base}/lookups`),
        items: (q = '') => api(`${base}/items`, { query: q ? { q } : {} }),

        schemes: (query = {}) => api(`${base}/schemes`, { query }),
        scheme: (id) => api(`${base}/schemes/${id}`),
        createScheme: (body) => api(`${base}/schemes`, { method: 'POST', body }),
        updateScheme: (id, body) => api(`${base}/schemes/${id}`, { method: 'PATCH', body }),
        schemeStep: (id, step, body) => api(`${base}/schemes/${id}/${step}`, { method: 'POST', body }),
        claimScheme: (id) => api(`${base}/schemes/${id}/claims`, { method: 'POST', body: {} }),

        budgets: (query = {}) => api(`${base}/budgets`, { query }),
        budget: (id) => api(`${base}/budgets/${id}`),
        createBudget: (body) => api(`${base}/budgets`, { method: 'POST', body }),
        updateBudget: (id, body) => api(`${base}/budgets/${id}`, { method: 'PATCH', body }),
        closeBudget: (id, body) => api(`${base}/budgets/${id}/close`, { method: 'POST', body }),
    };
}
