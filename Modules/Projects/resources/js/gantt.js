/**
 * Day arithmetic and shapes for the Gantt chart (PJ-8). Days are plain
 * "YYYY-MM-DD" strings counted in UTC, so a chart never shifts by the
 * viewer's timezone. The server checks every move again.
 */
const DAY = 86400000;

export function toTime(day) {
    const [y, m, d] = day.split('-').map(Number);
    return Date.UTC(y, m - 1, d);
}
export function addDays(day, count) {
    return new Date(toTime(day) + count * DAY).toISOString().slice(0, 10);
}
export function daysBetween(from, to) {
    return Math.round((toTime(to) - toTime(from)) / DAY);
}
/** 0 = Sunday … 6 = Saturday. */
export function weekday(day) {
    return new Date(toTime(day)).getUTCDay();
}

/** A task's bar: from its start (else its due day) to its due day (else its start); null without days. */
export function span(task) {
    const begin = task.starts_on ?? task.due_on;
    const end = task.due_on ?? task.starts_on;
    return begin ? { begin, end } : null;
}

/** The days the chart shows: everything planned, today, a little room on both sides. */
export function chartRange({ project, today, tasks, milestones }) {
    const days = [today, project.starts_on, project.due_on];
    for (const task of tasks) {
        const bar = span(task);
        if (bar) days.push(bar.begin, bar.end);
    }
    for (const item of milestones) days.push(item.due_on);
    const known = days.filter(Boolean).sort();
    return { from: addDays(known[0], -2), to: addDays(known[known.length - 1], 7) };
}

/** New days after dragging a bar by `delta` days: "move" keeps its length, "end" changes its last day. */
export function draggedDays(task, mode, delta) {
    const bar = span(task);
    if (mode === 'end') {
        const end = addDays(bar.end, delta);
        if (end < bar.begin) return null;
        return task.starts_on ? { starts_on: task.starts_on, due_on: end } : { starts_on: bar.begin, due_on: end };
    }
    return {
        starts_on: task.starts_on ? addDays(task.starts_on, delta) : null,
        due_on: task.due_on ? addDays(task.due_on, delta) : null,
    };
}

/** Whether following the links from one task leads to the other (a new link back would make a circle). */
export function reaches(links, from, to) {
    const seen = new Set();
    const stack = [from];
    while (stack.length) {
        const at = stack.pop();
        if (at === to) return true;
        if (seen.has(at)) continue;
        seen.add(at);
        for (const link of links) if (link.from_task_id === at) stack.push(link.to_task_id);
    }
    return false;
}

/** Tasks in date order for the phone list; those without days last, in board order. */
export function byDate(tasks) {
    return [...tasks].sort((a, b) => {
        const x = span(a)?.begin ?? '9999';
        const y = span(b)?.begin ?? '9999';
        return x === y ? a.sort_order - b.sort_order : x < y ? -1 : 1;
    });
}
