import { api } from '@/lib/http';

/**
 * Calls to the calendar API at a unit. The server checks every access again
 * (permission at the unit, the module on, the holiday modules' own
 * permissions, versions); these only shape the requests.
 */
export function calendarApi(organizationId) {
    const base = `/api/organizations/${organizationId}/calendar`;

    return {
        setup: () => api(`${base}/setup`),
        agenda: (from, to) => api(`${base}/agenda`, { query: { from, to } }),
        event: (id) => api(`${base}/events/${id}`),
        saveEvent: (body, id = null) => (id ? api(`${base}/events/${id}`, { method: 'PATCH', body }) : api(`${base}/events`, { method: 'POST', body })),
        removeEvent: (id) => api(`${base}/events/${id}`, { method: 'DELETE' }),
        setPicture: (id, file) => {
            const body = new FormData();
            body.append('picture', file);
            return api(`${base}/events/${id}/picture`, { method: 'POST', body });
        },
        removePicture: (id) => api(`${base}/events/${id}/picture`, { method: 'DELETE' }),
        addHoliday: (body) => api(`${base}/holidays`, { method: 'POST', body }),
        removeHoliday: (target, id) => api(`${base}/holidays/${target}/${id}`, { method: 'DELETE' }),
        publicHolidays: (year) => api(`${base}/public-holidays`, { query: { year } }),
        importHolidays: (body) => api(`${base}/public-holidays/import`, { method: 'POST', body }),
    };
}

/** The portal: the student's own calendar, or (with a record) a child's. */
export const portalCalendarApi = {
    show: (record, from, to) => api('/api/portal/calendar', { query: { ...(record ? { record } : {}), from, to } }),
};
