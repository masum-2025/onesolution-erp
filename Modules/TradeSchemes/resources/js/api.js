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

        targets: (query = {}) => api(`${base}/targets`, { query }),
        target: (id) => api(`${base}/targets/${id}`),
        createTarget: (body) => api(`${base}/targets`, { method: 'POST', body }),
        updateTarget: (id, body) => api(`${base}/targets/${id}`, { method: 'PATCH', body }),
        targetStep: (id, step, body) => api(`${base}/targets/${id}/${step}`, { method: 'POST', body }),

        plans: (query = {}) => api(`${base}/commission-plans`, { query }),
        plan: (id) => api(`${base}/commission-plans/${id}`),
        createPlan: (body) => api(`${base}/commission-plans`, { method: 'POST', body }),
        updatePlan: (id, body) => api(`${base}/commission-plans/${id}`, { method: 'PATCH', body }),
        planStep: (id, step, body) => api(`${base}/commission-plans/${id}/${step}`, { method: 'POST', body }),

        runs: (query = {}) => api(`${base}/commission-runs`, { query }),
        run: (id) => api(`${base}/commission-runs/${id}`),
        createRun: (body) => api(`${base}/commission-runs`, { method: 'POST', body }),
        runStep: (id, step, body) => api(`${base}/commission-runs/${id}/${step}`, { method: 'POST', body }),

        claims: (query = {}) => api(`${base}/claims`, { query }),
        claimStep: (id, step, body) => api(`${base}/claims/${id}/${step}`, { method: 'POST', body }),
    };
}

/** A dealer's own targets and claims in the client's portal (the portal record it is linked to). */
export const portalTradeSchemesApi = {
    show: (record) => api('/api/portal/trade-schemes', { query: { record } }),
};
