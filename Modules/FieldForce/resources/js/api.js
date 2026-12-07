import { api } from '@/lib/http';

/** Calls to the Field force API at a unit. The server checks every access again; these only shape the requests. */
export function fieldForceApi(organizationId) {
    const base = `/api/organizations/${organizationId}/field-force`;

    return {
        mine: () => api(`${base}/me/visits`),
        outlets: (search) => api(`${base}/me/outlets`, { query: { search } }),
        // { op_id, dealer_id, latitude_micro?, longitude_micro?, accuracy_m? }
        start: (body) => api(`${base}/me/visits`, { method: 'POST', body }),
        // { op_id, outcome, note? }
        finish: (id, body) => api(`${base}/me/visits/${id}/finish`, { method: 'POST', body }),
        // { from, to, employee_id?, territory_id?, flagged?, page? }
        visits: (query) => api(`${base}/visits`, { query }),
        lookups: () => api(`${base}/visits/lookups`),
    };
}
