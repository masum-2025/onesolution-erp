import { api } from '@/lib/http';

/**
 * Calls to the class routine API at a unit. The server checks every access
 * again (permission at the unit, the module on, the section's campus, clashes);
 * these only shape the requests.
 */
export function timetableApi(organizationId) {
    const base = `/api/organizations/${organizationId}/timetable`;

    return {
        setup: () => api(`${base}/setup`),
        bells: () => api(`${base}/bells`),
        saveBells: (body, id = null) => (id ? api(`${base}/bells/${id}`, { method: 'PATCH', body }) : api(`${base}/bells`, { method: 'POST', body })),
        removeBells: (id, version) => api(`${base}/bells/${id}`, { method: 'DELETE', body: { base_version: version } }),
        rooms: () => api(`${base}/rooms`),
        saveRoom: (body, id = null) => (id ? api(`${base}/rooms/${id}`, { method: 'PATCH', body }) : api(`${base}/rooms`, { method: 'POST', body })),
        removeRoom: (id, version) => api(`${base}/rooms/${id}`, { method: 'DELETE', body: { base_version: version } }),
        start: (body) => api(`${base}/routines`, { method: 'POST', body }),
        routine: (id) => api(`${base}/routines/${id}`),
        changeBells: (id, bellScheduleId, version) => api(`${base}/routines/${id}`, { method: 'PATCH', body: { bell_schedule_id: bellScheduleId, base_version: version } }),
        publish: (id, version) => api(`${base}/routines/${id}/publish`, { method: 'POST', body: { base_version: version } }),
        copy: (id, fromId) => api(`${base}/routines/${id}/copy`, { method: 'POST', body: { from_timetable_id: fromId } }),
        addSlot: (id, body) => api(`${base}/routines/${id}/slots`, { method: 'POST', body }),
        changeSlot: (id, slotId, body) => api(`${base}/routines/${id}/slots/${slotId}`, { method: 'PATCH', body }),
        removeSlot: (id, slotId, version) => api(`${base}/routines/${id}/slots/${slotId}`, { method: 'DELETE', body: { base_version: version } }),
        check: (id, body) => api(`${base}/routines/${id}/check`, { method: 'POST', body }),
        mine: () => api(`${base}/mine`),
        teacher: (employeeId) => api(`${base}/teachers/${employeeId}`),
        roomWeek: (roomId) => api(`${base}/rooms/${roomId}/week`),
        clashes: (date) => api(`${base}/clashes`, { query: { date } }),
        // Every active subject of the institution (Education's list); the server keeps a class to the section's curriculum.
    };
}

/** The portal: a student's own routine, or (with a record) a child's. */
export const portalTimetableApi = {
    show: (record) => api('/api/portal/timetable', { query: record ? { record } : {} }),
};
