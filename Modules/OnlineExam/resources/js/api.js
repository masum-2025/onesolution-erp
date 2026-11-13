import { api } from '@/lib/http';

/**
 * Calls to the online exam API at a unit. The server checks every access
 * again (permission at the unit, the module on, the subject being one the
 * person teaches); these only shape the requests.
 */
export function onlineExamApi(organizationId) {
    const base = `/api/organizations/${organizationId}/online-exam`;

    return {
        setup: () => api(`${base}/setup`),
        instructions: () => api(`${base}/instructions`),
        createInstruction: (body) => api(`${base}/instructions`, { method: 'POST', body }),
        updateInstruction: (id, body) => api(`${base}/instructions/${id}`, { method: 'PATCH', body }),
        removeInstruction: (id) => api(`${base}/instructions/${id}`, { method: 'DELETE' }),
        questions: (query) => api(`${base}/questions`, { query }),
        createQuestion: (body) => api(`${base}/questions`, { method: 'POST', body }),
        updateQuestion: (id, body) => api(`${base}/questions/${id}`, { method: 'PATCH', body }),
        removeQuestion: (id) => api(`${base}/questions/${id}`, { method: 'DELETE' }),
        setImage: (id, file) => api(`${base}/questions/${id}/image`, { method: 'POST', body: imageForm(file) }),
        removeImage: (id) => api(`${base}/questions/${id}/image`, { method: 'DELETE' }),
        tests: (query) => api(`${base}/tests`, { query }),
        test: (id) => api(`${base}/tests/${id}`),
        createTest: (body) => api(`${base}/tests`, { method: 'POST', body }),
        updateTest: (id, body) => api(`${base}/tests/${id}`, { method: 'PATCH', body }),
        removeTest: (id) => api(`${base}/tests/${id}`, { method: 'DELETE' }),
        // step: publish or close
        move: (id, step, version) => api(`${base}/tests/${id}/${step}`, { method: 'POST', body: { base_version: version } }),
        results: (id) => api(`${base}/tests/${id}/results`),
        attempt: (id) => api(`${base}/attempts/${id}`),
        mark: (id, marks, version) => api(`${base}/attempts/${id}/mark`, { method: 'POST', body: { marks, base_version: version } }),
        examParts: (id) => api(`${base}/tests/${id}/exam-parts`),
        sendToPaper: (id, partId) => api(`${base}/tests/${id}/send-to-paper`, { method: 'POST', body: { part_id: partId } }),
    };
}

/** The portal: a student's tests (or, with a record, a child's), taking one, its result. */
export const portalExamApi = {
    list: (record) => api('/api/portal/online-exams', { query: record ? { record } : {} }),
    start: (testId) => api(`/api/portal/online-exams/${testId}/start`, { method: 'POST', body: {} }),
    attempt: (attemptId, record) => api(`/api/portal/online-exams/attempts/${attemptId}`, { query: record ? { record } : {} }),
    answer: (attemptId, body) => api(`/api/portal/online-exams/attempts/${attemptId}/answers`, { method: 'PUT', body }),
    submit: (attemptId, key) => api(`/api/portal/online-exams/attempts/${attemptId}/submit`, { method: 'POST', body: { key } }),
};

function imageForm(file) {
    const form = new FormData();
    form.append('image', file);
    return form;
}
