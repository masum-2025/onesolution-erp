import { api } from '@/lib/http';

/**
 * Calls to an organization's projects. The server checks every access again
 * (permission, unit, the people on a task, module on); these only shape the requests.
 */
export function projectsApi(organizationId) {
    const base = `/api/organizations/${organizationId}/projects`;

    return {
        options: () => api(`${base}/options`),
        clients: (q, kind) => api(`${base}/clients`, { query: { q: q || undefined, kind: kind || undefined } }),
        addClient: (body) => api(`${base}/clients`, { method: 'POST', body }),
        list: (query) => api(base, { query }),
        project: (id) => api(`${base}/${id}`),
        open: (body) => api(base, { method: 'POST', body }),
        update: (id, body) => api(`${base}/${id}`, { method: 'PATCH', body }),
        step: (id, step, version, reason) => api(`${base}/${id}/${step}`, { method: 'POST', body: { base_version: version, ...(reason ? { reason } : {}) } }),

        addTask: (projectId, body) => api(`${base}/${projectId}/tasks`, { method: 'POST', body }),
        updateTask: (projectId, id, body) => api(`${base}/${projectId}/tasks/${id}`, { method: 'PATCH', body }),
        moveTask: (projectId, id, status, version) => api(`${base}/${projectId}/tasks/${id}/status`, { method: 'POST', body: { status, base_version: version } }),
        people: (projectId, id, userIds, leadId, version) => api(`${base}/${projectId}/tasks/${id}/people`, { method: 'PUT', body: { user_ids: userIds, lead_id: leadId || null, base_version: version } }),
        order: (projectId, ids) => api(`${base}/${projectId}/tasks/order`, { method: 'POST', body: { ids } }),
        notes: (projectId, id) => api(`${base}/${projectId}/tasks/${id}/notes`),
        addNote: (projectId, id, body) => api(`${base}/${projectId}/tasks/${id}/notes`, { method: 'POST', body: { body } }),
        // A task's checklist (PJ-1); writes answer with the task's new "done/total" as `task`.
        items: (projectId, id) => api(`${base}/${projectId}/tasks/${id}/items`),
        addItem: (projectId, id, body) => api(`${base}/${projectId}/tasks/${id}/items`, { method: 'POST', body }),
        changeItem: (projectId, id, itemId, body) => api(`${base}/${projectId}/tasks/${id}/items/${itemId}`, { method: 'PATCH', body }),
        removeItem: (projectId, id, itemId, version) => api(`${base}/${projectId}/tasks/${id}/items/${itemId}`, { method: 'DELETE', body: { base_version: version } }),
        orderItems: (projectId, id, ids) => api(`${base}/${projectId}/tasks/${id}/items/order`, { method: 'POST', body: { ids } }),
        // The project's team (PJ-2): manager, member or viewer.
        team: (projectId) => api(`${base}/${projectId}/team`),
        addMember: (projectId, body) => api(`${base}/${projectId}/team`, { method: 'POST', body }),
        changeMember: (projectId, id, role, version) => api(`${base}/${projectId}/team/${id}`, { method: 'PATCH', body: { role, base_version: version } }),
        removeMember: (projectId, id, version) => api(`${base}/${projectId}/team/${id}`, { method: 'DELETE', body: { base_version: version } }),
        // Milestones (PJ-3): a due day and a share of the price; "bill" makes Accounting's draft invoice.
        milestones: (projectId) => api(`${base}/${projectId}/milestones`),
        addMilestone: (projectId, body) => api(`${base}/${projectId}/milestones`, { method: 'POST', body }),
        changeMilestone: (projectId, id, body) => api(`${base}/${projectId}/milestones/${id}`, { method: 'PATCH', body }),
        markMilestone: (projectId, id, status, version) => api(`${base}/${projectId}/milestones/${id}/status`, { method: 'POST', body: { status, base_version: version } }),
        billMilestone: (projectId, id, issueDate, version) => api(`${base}/${projectId}/milestones/${id}/bill`, { method: 'POST', body: { issue_date: issueDate, base_version: version } }),
        removeMilestone: (projectId, id, version) => api(`${base}/${projectId}/milestones/${id}`, { method: 'DELETE', body: { base_version: version } }),

        // Files (PJ-5): a project's or one task's; each opens through a short signed link.
        files: (projectId, taskId) => api(`${base}/${projectId}/files`, { query: { task: taskId || undefined } }),
        uploadFile: (projectId, file, { task_id: taskId, shared_with_client: shared, op_id: opId } = {}) => {
            const body = new FormData();
            body.append('file', file);
            if (taskId) body.append('task_id', taskId);
            if (shared) body.append('shared_with_client', '1');
            if (opId) body.append('op_id', opId);
            return api(`${base}/${projectId}/files`, { method: 'POST', body });
        },
        changeFile: (projectId, id, body) => api(`${base}/${projectId}/files/${id}`, { method: 'PATCH', body }),
        removeFile: (projectId, id, version) => api(`${base}/${projectId}/files/${id}`, { method: 'DELETE', body: { base_version: version } }),
        fileLink: (projectId, id) => api(`${base}/${projectId}/files/${id}/link`),
        // Timesheets (PJ-6): own time on a project or task; approval, unlock, the hourly rate and billing.
        time: (projectId, query) => api(`${base}/${projectId}/time`, { query }),
        logTime: (projectId, body) => api(`${base}/${projectId}/time`, { method: 'POST', body }),
        changeTime: (projectId, id, body) => api(`${base}/${projectId}/time/${id}`, { method: 'PATCH', body }),
        removeTime: (projectId, id, version) => api(`${base}/${projectId}/time/${id}`, { method: 'DELETE', body: { base_version: version } }),
        approveTime: (projectId, ids) => api(`${base}/${projectId}/time/approve`, { method: 'POST', body: { entry_ids: ids } }),
        returnTime: (projectId, ids, note) => api(`${base}/${projectId}/time/return`, { method: 'POST', body: { entry_ids: ids, note } }),
        unlockTime: (projectId, id, version, reason) => api(`${base}/${projectId}/time/${id}/unlock`, { method: 'POST', body: { base_version: version, reason } }),
        billTime: (projectId, issueDate) => api(`${base}/${projectId}/time/bill`, { method: 'POST', body: { issue_date: issueDate } }),
        setRate: (projectId, rateMinor, version) => api(`${base}/${projectId}/rate`, { method: 'PATCH', body: { hourly_rate_minor: rateMinor, base_version: version } }),
        week: (day) => api(`${base}/timesheet`, { query: { week: day } }),
        sendWeek: (day) => api(`${base}/timesheet/submit`, { method: 'POST', body: { week: day } }),
        waitingTime: () => api(`${base}/timesheet/waiting`),
        // Budget (PJ-7): lines, spent from approved time and other modules; people's cost rates at the company.
        budget: (projectId) => api(`${base}/${projectId}/budget`),
        addBudgetLine: (projectId, body) => api(`${base}/${projectId}/budget`, { method: 'POST', body }),
        changeBudgetLine: (projectId, id, body) => api(`${base}/${projectId}/budget/${id}`, { method: 'PATCH', body }),
        removeBudgetLine: (projectId, id, version) => api(`${base}/${projectId}/budget/${id}`, { method: 'DELETE', body: { base_version: version } }),
        costRates: () => api(`${base}/cost-rates`),
        setCostRate: (body) => api(`${base}/cost-rates`, { method: 'POST', body }),
        removeCostRate: (id, version) => api(`${base}/cost-rates/${id}`, { method: 'DELETE', body: { base_version: version } }),
        // Gantt (PJ-8): tasks with their days, links and milestones; links; new days (preview first).
        gantt: (projectId) => api(`${base}/${projectId}/gantt`),
        addLink: (projectId, fromId, toId) => api(`${base}/${projectId}/links`, { method: 'POST', body: { from_task_id: fromId, to_task_id: toId } }),
        removeLink: (projectId, id) => api(`${base}/${projectId}/links/${id}`, { method: 'DELETE' }),
        schedule: (projectId, taskId, body) => api(`${base}/${projectId}/tasks/${taskId}/schedule`, { method: 'POST', body }),
        // Money (PRJ-2): CRM's quotes and Accounting's invoices of the project.
        money: (projectId) => api(`${base}/${projectId}/money`),
        quote: (projectId, kind, lines) => api(`${base}/${projectId}/quotes`, { method: 'POST', body: { kind, lines } }),
        sendQuote: (projectId, quoteId) => api(`${base}/${projectId}/quotes/${quoteId}/send`, { method: 'POST' }),
        sendInvoice: (projectId, invoiceId) => api(`${base}/${projectId}/invoices/${invoiceId}/send`, { method: 'POST' }),
        // A connected client's payment advice: step "record" (account_id, settled_on) or "not-received" (reason).
        decideAdvice: (projectId, adviceId, step, body) => api(`${base}/${projectId}/advices/${adviceId}/${step}`, { method: 'POST', body }),
        invoice: (projectId, issueDate, lines) => api(`${base}/${projectId}/invoices`, { method: 'POST', body: { issue_date: issueDate, lines } }),
        clientToCrm: (projectId, version) => api(`${base}/${projectId}/client/crm`, { method: 'POST', body: { base_version: version } }),
        // Renewal requests from connected clients, and the result sent back (optional, over a connection).
        requests: (newOnly = false) => api(`${base}/requests`, { query: { new: newOnly ? 1 : undefined } }),
        acceptRequest: (id, body) => api(`${base}/requests/${id}/accept`, { method: 'POST', body }),
        declineRequest: (id, reason) => api(`${base}/requests/${id}/decline`, { method: 'POST', body: { reason } }),
        sendResult: (projectId, fields, file) => {
            const body = new FormData();
            for (const [key, value] of Object.entries(fields)) if (value) body.append(key, value);
            if (file) body.append('file', file);
            return api(`${base}/${projectId}/result`, { method: 'POST', body });
        },
        mine: (done = false) => api(`${base}/my-tasks`, { query: { done: done ? 1 : undefined } }),

        templates: (all = false, kind = undefined) => api(`${base}/templates`, { query: { all: all ? 1 : undefined, kind } }),
        template: (id) => api(`${base}/templates/${id}`),
        addTemplate: (body) => api(`${base}/templates`, { method: 'POST', body }),
        updateTemplate: (id, body) => api(`${base}/templates/${id}`, { method: 'PATCH', body }),
        // PJ-4: a template's steps as tasks here; the project, or one task, kept as a template.
        tasksFromTemplate: (projectId, body) => api(`${base}/${projectId}/tasks/from-template`, { method: 'POST', body }),
        saveAsTemplate: (projectId, name) => api(`${base}/${projectId}/to-template`, { method: 'POST', body: { name } }),
        taskToTemplate: (projectId, taskId, templateId, version) => api(`${base}/${projectId}/tasks/${taskId}/to-template`, { method: 'POST', body: { template_id: templateId, base_version: version } }),
    };
}
