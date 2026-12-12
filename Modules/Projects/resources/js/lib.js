import { amountToMinor, latinDigits } from '@/lib/numbers';
import { quantityToMilli as sharedQuantityToMilli } from '@/lib/quantities';

// Shared helpers, passed on so this module's screens keep importing them from here.
export { amountToMinor };

/**
 * Small helpers of the projects screens. Overdue and counts come from the
 * server (the company's today); these only show them.
 */

export const TASK_STATUSES = ['todo', 'doing', 'blocked', 'done'];

/** Badge tone of a project's status; its word is always shown next to it (never colour alone). */
export function projectTone(status) {
    return { planned: 'neutral', active: 'ok', on_hold: 'warn', done: 'outline', cancelled: 'outline' }[status] ?? 'neutral';
}

export function taskTone(status) {
    return { todo: 'neutral', doing: 'ok', blocked: 'warn', done: 'outline' }[status] ?? 'neutral';
}

/** Whole per cent of tasks done (0 when there are none). */
export function progress(tasks) {
    if (!tasks?.total) return 0;
    return Math.floor((tasks.done * 100) / tasks.total);
}

/** A file's size to show: whole KB (at least 1) below a megabyte, MB with one decimal above. */
export function fileSize(bytes) {
    const mb = 1024 * 1024;
    if (bytes >= mb) return { unit: 'mb', size: Math.round((bytes / mb) * 10) / 10 };

    return { unit: 'kb', size: Math.max(1, Math.round(bytes / 1024)) };
}

/** Tasks by status, each column in the project's order. */
export function columns(tasks) {
    const byStatus = Object.fromEntries(TASK_STATUSES.map((status) => [status, []]));
    for (const task of [...tasks].sort((a, b) => a.sort_order - b.sort_order)) (byStatus[task.status] ??= []).push(task);
    return byStatus;
}

/**
 * The project's task order after a card is dropped: before another card
 * (beforeId), or at the end of a column (beforeId null). Returns all ids
 * in the new order; the dropped task takes the column's status.
 */
export function orderAfterDrop(tasks, draggedId, status, beforeId = null) {
    const sorted = [...tasks].sort((a, b) => a.sort_order - b.sort_order);
    const dragged = sorted.find((task) => task.id === draggedId);
    if (!dragged) return sorted.map((task) => task.id);
    const rest = sorted.filter((task) => task.id !== draggedId);
    let index = beforeId ? rest.findIndex((task) => task.id === beforeId) : -1;
    if (index < 0) {
        // The end of the column: after its last task (or at the very end when it is empty).
        const last = rest.map((task) => task.status).lastIndexOf(status);
        index = last < 0 ? rest.length : last + 1;
    }
    rest.splice(index, 0, { ...dragged, status });
    return rest.map((task) => task.id);
}

/** Up to two letters of a person's name, for the small round marks. */
export function initials(name) {
    const parts = String(name ?? '').trim().split(/\s+/).filter(Boolean);
    if (!parts.length) return '?';
    return (parts.length === 1 ? parts[0].slice(0, 2) : parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

/** Typed quantity -> thousandths ("1.5" -> 1500); null when not above zero or finer than 0.001. */
export function quantityToMilli(text) {
    return sharedQuantityToMilli(text, { aboveZero: true, wholeDigits: 9 });
}

/**
 * My tasks in groups: overdue, due within a week of today, later, and with no due day.
 * Days are plain "YYYY-MM-DD" (the company's), compared as text.
 */
export function groupMine(tasks, today) {
    const week = new Date(`${today}T00:00:00Z`);
    week.setUTCDate(week.getUTCDate() + 7);
    const weekEnd = week.toISOString().slice(0, 10);
    const groups = { overdue: [], week: [], later: [], none: [] };
    for (const task of tasks) {
        if (!task.due_on) groups.none.push(task);
        else if (task.due_on < today && task.status !== 'done') groups.overdue.push(task);
        else if (task.due_on <= weekEnd) groups.week.push(task);
        else groups.later.push(task);
    }
    return groups;
}

/**
 * Typed time -> whole minutes (PJ-6): "1:30", "1.5" (hours), "90m", "2h"; Bangla digits too.
 * Null when empty, not above zero, or over a day.
 */
export function minutesFromText(text) {
    const clean = latinDigits(text).trim().toLowerCase().replace(/\s+/g, '');
    let minutes = null;
    let match;
    if ((match = clean.match(/^(\d{1,2}):([0-5]\d)$/))) minutes = Number(match[1]) * 60 + Number(match[2]);
    else if ((match = clean.match(/^(\d{1,4})m$/))) minutes = Number(match[1]);
    else if ((match = clean.match(/^(\d{1,2}(?:[.,]\d{1,2})?)h?$/))) minutes = Math.round(Number(match[1].replace(',', '.')) * 60);
    return minutes !== null && minutes > 0 && minutes <= 1440 ? minutes : null;
}

/** Minutes as "h:mm" (Latin digits; the screens pass it through formatNumber where needed). */
export function hoursText(minutes) {
    const total = Math.max(0, Math.round(minutes ?? 0));
    return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`;
}

/** The seven "YYYY-MM-DD" days of a week starting on `start`. */
export function weekDays(start) {
    const first = new Date(`${start}T00:00:00Z`);
    return Array.from({ length: 7 }, (_, index) => {
        const day = new Date(first);
        day.setUTCDate(first.getUTCDate() + index);
        return day.toISOString().slice(0, 10);
    });
}

/** A day moved by whole days ("YYYY-MM-DD"). */
export function shiftDay(day, days) {
    const date = new Date(`${day}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);
    return date.toISOString().slice(0, 10);
}

/** Badge tone of a time entry's status; its word is always shown next to it. */
export function timeTone(status) {
    return { draft: 'neutral', submitted: 'warn', approved: 'ok', returned: 'bad' }[status] ?? 'neutral';
}
