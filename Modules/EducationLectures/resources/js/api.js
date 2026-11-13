import { api } from '@/lib/http';

/**
 * Calls to the class lectures API at a unit. The server checks every access
 * again (permission at the unit, the module on, the subject being one the
 * person teaches, the section's campus); these only shape the requests.
 */
export function lecturesApi(organizationId) {
    const base = `/api/organizations/${organizationId}/lectures`;

    return {
        setup: () => api(`${base}/setup`),
        list: (query) => api(base, { query }),
        get: (id) => api(`${base}/${id}`),
        create: (body) => api(base, { method: 'POST', body }),
        update: (id, body) => api(`${base}/${id}`, { method: 'PATCH', body }),
        remove: (id) => api(`${base}/${id}`, { method: 'DELETE' }),
        publish: (id, version) => api(`${base}/${id}/publish`, { method: 'POST', body: { base_version: version } }),
        approve: (id, version) => api(`${base}/${id}/approve`, { method: 'POST', body: { base_version: version } }),
        withdraw: (id, version, reason) => api(`${base}/${id}/withdraw`, { method: 'POST', body: { base_version: version, reason } }),
        addFile: (id, file) => api(`${base}/${id}/files`, { method: 'POST', body: fileForm(file) }),
        removeFile: (id, fileId) => api(`${base}/${id}/files/${fileId}`, { method: 'DELETE' }),
    };
}

/** The portal: a student's own lectures, or (with a record) a child's. */
export const portalLecturesApi = {
    list: (record, query = {}) => api('/api/portal/lectures', { query: { ...query, ...(record ? { record } : {}) } }),
};

/** Homework at a unit: give, publish, close, check the answers. */
export function homeworkApi(organizationId) {
    const base = `/api/organizations/${organizationId}/homework`;

    return {
        list: (query) => api(base, { query }),
        get: (id) => api(`${base}/${id}`),
        create: (body) => api(base, { method: 'POST', body }),
        update: (id, body) => api(`${base}/${id}`, { method: 'PATCH', body }),
        remove: (id) => api(`${base}/${id}`, { method: 'DELETE' }),
        // step: publish, close or reopen
        move: (id, step, version) => api(`${base}/${id}/${step}`, { method: 'POST', body: { base_version: version } }),
        withdraw: (id, version, reason) => api(`${base}/${id}/withdraw`, { method: 'POST', body: { base_version: version, reason } }),
        addFile: (id, file) => api(`${base}/${id}/files`, { method: 'POST', body: fileForm(file) }),
        removeFile: (id, fileId) => api(`${base}/${id}/files/${fileId}`, { method: 'DELETE' }),
        submissions: (id) => api(`${base}/${id}/submissions`),
        check: (id, submissionId, body) => api(`${base}/${id}/submissions/${submissionId}/check`, { method: 'POST', body }),
    };
}

/** Live classes at a unit: schedule, cancel, take attendance. */
export function liveClassesApi(organizationId) {
    const base = `/api/organizations/${organizationId}/live-classes`;

    return {
        list: (query) => api(base, { query }),
        get: (id) => api(`${base}/${id}`),
        create: (body) => api(base, { method: 'POST', body }),
        update: (id, body) => api(`${base}/${id}`, { method: 'PATCH', body }),
        cancel: (id, version, reason) => api(`${base}/${id}/cancel`, { method: 'POST', body: { base_version: version, reason } }),
        attendance: (id) => api(`${base}/${id}/attendance`),
        mark: (id, body) => api(`${base}/${id}/attendance`, { method: 'POST', body }),
    };
}

/** The portal: homework and live classes of a student (or, with a record, a child). */
export const portalClassworkApi = {
    homework: (record, query = {}) => api('/api/portal/homework', { query: { ...query, ...(record ? { record } : {}) } }),
    submit: (homeworkId, body) => api(`/api/portal/homework/${homeworkId}/submission`, { method: 'POST', body }),
    addFile: (homeworkId, file) => api(`/api/portal/homework/${homeworkId}/submission/files`, { method: 'POST', body: fileForm(file) }),
    removeFile: (homeworkId, fileId) => api(`/api/portal/homework/${homeworkId}/submission/files/${fileId}`, { method: 'DELETE' }),
    liveClasses: (record) => api('/api/portal/live-classes', { query: record ? { record } : {} }),
    join: (classId, record) => api(`/api/portal/live-classes/${classId}/join`, { method: 'POST', body: record ? { record } : {} }),
};

function fileForm(file) {
    const form = new FormData();
    form.append('file', file);
    return form;
}
