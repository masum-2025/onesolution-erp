import { api } from '@/lib/http';

/**
 * Calls to the library API at a unit. The server checks every access again
 * (permission at the unit, the module on); these only shape the requests.
 */
export function libraryApi(organizationId) {
    const base = `/api/organizations/${organizationId}/library`;

    return {
        setup: () => api(`${base}/setup`),
        summary: (query) => api(`${base}/reports/summary`, { query }),

        books: (query) => api(`${base}/books`, { query }),
        book: (id) => api(`${base}/books/${id}`),
        createBook: (body) => api(`${base}/books`, { method: 'POST', body }),
        updateBook: (id, body) => api(`${base}/books/${id}`, { method: 'PATCH', body }),
        removeBook: (id, version) => api(`${base}/books/${id}`, { method: 'DELETE', body: { base_version: version } }),
        addCopies: (id, body) => api(`${base}/books/${id}/copies`, { method: 'POST', body }),
        updateCopy: (id, body) => api(`${base}/copies/${id}`, { method: 'PATCH', body }),
        removeCopy: (id, version) => api(`${base}/copies/${id}`, { method: 'DELETE', body: { base_version: version } }),
        setCover: (id, file) => api(`${base}/books/${id}/cover`, { method: 'POST', body: fileForm('image', file) }),
        removeCover: (id) => api(`${base}/books/${id}/cover`, { method: 'DELETE' }),

        members: (query) => api(`${base}/members`, { query }),
        member: (id) => api(`${base}/members/${id}`),
        candidates: (query) => api(`${base}/members/candidates`, { query }),
        createMembers: (body) => api(`${base}/members`, { method: 'POST', body }),
        updateMember: (id, body) => api(`${base}/members/${id}`, { method: 'PATCH', body }),
        removeMember: (id, version) => api(`${base}/members/${id}`, { method: 'DELETE', body: { base_version: version } }),

        loans: (query) => api(`${base}/loans`, { query }),
        renew: (id, version) => api(`${base}/loans/${id}/renew`, { method: 'POST', body: { base_version: version } }),
        lost: (id, version) => api(`${base}/loans/${id}/lost`, { method: 'POST', body: { base_version: version } }),

        fines: (query) => api(`${base}/fines`, { query }),
        collect: (id, method, version) => api(`${base}/fines/${id}/collect`, { method: 'POST', body: { method, base_version: version } }),
        waive: (id, reason, version) => api(`${base}/fines/${id}/waive`, { method: 'POST', body: { reason, base_version: version } }),
        bill: (id) => api(`${base}/fines/${id}/bill`, { method: 'POST', body: {} }),

        lookup: (code) => api(`${base}/desk/lookup`, { query: { code } }),
        issue: (body) => api(`${base}/desk/issue`, { method: 'POST', body }),
        receive: (body) => api(`${base}/desk/return`, { method: 'POST', body }),

        ebooks: (query) => api(`${base}/ebooks`, { query }),
        ebookLink: (id) => api(`${base}/ebooks/${id}/link`),
        createEbook: (form) => api(`${base}/ebooks`, { method: 'POST', body: form }),
        updateEbook: (id, body) => api(`${base}/ebooks/${id}`, { method: 'PATCH', body }),
        replaceEbookFile: (id, form) => api(`${base}/ebooks/${id}/file`, { method: 'POST', body: form }),
        removeEbook: (id, version) => api(`${base}/ebooks/${id}`, { method: 'DELETE', body: { base_version: version } }),
        setEbookCover: (id, file) => api(`${base}/ebooks/${id}/cover`, { method: 'POST', body: fileForm('image', file) }),
    };
}

/** The portal: a student's library (or, with a record, a child's) and a class e-book's link. */
export const portalLibraryApi = {
    view: (record) => api('/api/portal/library', { query: record ? { record } : {} }),
    ebookLink: (id, record) => api(`/api/portal/library/ebooks/${id}/link`, { query: record ? { record } : {} }),
};

export function fileForm(name, file, fields = {}) {
    const form = new FormData();
    form.append(name, file);
    for (const [key, value] of Object.entries(fields)) {
        if (value === null || value === undefined || value === '') continue;
        if (typeof value === 'object') {
            for (const [inner, text] of Object.entries(value)) if (text) form.append(`${key}[${inner}]`, text);
        } else {
            form.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : value);
        }
    }
    return form;
}
