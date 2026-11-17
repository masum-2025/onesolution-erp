import { api } from '@/lib/http';

/**
 * Calls to the lesson plan API at a unit. The server checks every access
 * again (permission at the unit, the module on, the section, the subject one
 * teaches, versions); these only shape the requests.
 */
export function lessonPlansApi(organizationId) {
    const base = `/api/organizations/${organizationId}/lesson-plans`;

    return {
        setup: (sessionId = null) => api(`${base}/setup`, { query: sessionId ? { session_id: sessionId } : {} }),
        syllabi: (query = {}) => api(`${base}/syllabi`, { query }),
        syllabus: (id) => api(`${base}/syllabi/${id}`),
        startSyllabus: (body) => api(`${base}/syllabi`, { method: 'POST', body }),
        saveNote: (id, note, version) => api(`${base}/syllabi/${id}`, { method: 'PATCH', body: { note, base_version: version } }),
        removeSyllabus: (id) => api(`${base}/syllabi/${id}`, { method: 'DELETE' }),
        setFile: (id, file) => {
            const body = new FormData();
            body.append('file', file);
            return api(`${base}/syllabi/${id}/file`, { method: 'POST', body });
        },
        removeFile: (id) => api(`${base}/syllabi/${id}/file`, { method: 'DELETE' }),
        addLessons: (id, titles) => api(`${base}/syllabi/${id}/lessons`, { method: 'POST', body: { titles } }),
        saveLesson: (id, body) => api(`${base}/lessons/${id}`, { method: 'PATCH', body }),
        removeLesson: (id) => api(`${base}/lessons/${id}`, { method: 'DELETE' }),
        addTopics: (lessonId, titles, periods = null) => api(`${base}/lessons/${lessonId}/topics`, { method: 'POST', body: { titles, periods } }),
        saveTopic: (id, body) => api(`${base}/topics/${id}`, { method: 'PATCH', body }),
        removeTopic: (id) => api(`${base}/topics/${id}`, { method: 'DELETE' }),
        plan: (sectionId, subjectId) => api(`${base}/plan`, { query: { section_id: sectionId, subject_id: subjectId } }),
        links: (sectionId, subjectId) => api(`${base}/plan/links`, { query: { section_id: sectionId, subject_id: subjectId } }),
        setDates: (topicId, body) => api(`${base}/plan/topics/${topicId}/dates`, { method: 'PUT', body }),
        done: (topicId, body) => api(`${base}/plan/topics/${topicId}/done`, { method: 'POST', body }),
        undo: (topicId, sectionId, version) => api(`${base}/plan/topics/${topicId}/done`, { method: 'DELETE', body: { section_id: sectionId, base_version: version } }),
        progress: (query = {}) => api(`${base}/progress`, { query }),
    };
}

/** The portal: what was taught in the student's own section, or (with a record) a child's. */
export const portalLessonPlansApi = {
    show: (record) => api('/api/portal/lesson-plans', { query: record ? { record } : {} }),
};
