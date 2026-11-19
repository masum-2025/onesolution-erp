import { api } from '@/lib/http';

/**
 * Calls to the Production planning API at a unit. The server checks every
 * access again (permission at the record's unit, module on); these only
 * shape the requests.
 */
export function planningApi(organizationId) {
    const base = `/api/organizations/${organizationId}/production-planning`;

    return {
        lookups: () => api(`${base}/lookups`),
        setup: () => api(`${base}/setup`),
        presets: () => api(`${base}/presets`),
        applyPreset: (key) => api(`${base}/presets/${key}/apply`, { method: 'POST' }),
        createCurve: (body) => api(`${base}/curves`, { method: 'POST', body }),
        updateCurve: (id, body) => api(`${base}/curves/${id}`, { method: 'PATCH', body }),
        createCapacity: (body) => api(`${base}/capacities`, { method: 'POST', body }),
        updateCapacity: (id, body) => api(`${base}/capacities/${id}`, { method: 'PATCH', body }),
        removeCapacity: (id, body) => api(`${base}/capacities/${id}`, { method: 'DELETE', body }),
        calendar: (query = {}) => api(`${base}/calendar-days`, { query }),
        createDay: (body) => api(`${base}/calendar-days`, { method: 'POST', body }),
        updateDay: (id, body) => api(`${base}/calendar-days/${id}`, { method: 'PATCH', body }),
        removeDay: (id, body) => api(`${base}/calendar-days/${id}`, { method: 'DELETE', body }),

        board: (query = {}) => api(`${base}/board`, { query }),
        unplanned: () => api(`${base}/orders/unplanned`),
        late: (query = {}) => api(`${base}/late`, { query }),
        mrp: (query = {}) => api(`${base}/mrp`, { query }),
        requisition: (orderId) => api(`${base}/orders/${orderId}/requisition`, { method: 'POST' }),

        plans: (query = {}) => api(`${base}/plans`, { query }),
        plan: (id) => api(`${base}/plans/${id}`),
        versusActual: (id) => api(`${base}/plans/${id}/vs-actual`),
        createPlan: (body) => api(`${base}/plans`, { method: 'POST', body }),
        updatePlan: (id, body) => api(`${base}/plans/${id}`, { method: 'PATCH', body }),
        planStep: (id, step, body) => api(`${base}/plans/${id}/${step}`, { method: 'POST', body }),
    };
}
