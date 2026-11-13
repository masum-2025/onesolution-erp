/** Helpers of the routine screens: plain functions, no Vue, so they are easy to test. */

/** "08:00:00" or "08:00" -> "08:00". */
export function hm(time) {
    return typeof time === 'string' ? time.slice(0, 5) : '';
}

/** A time people read, in the screen's own digits: "08:45" -> "08:45" (or "০৮:৪৫" with a Bangla formatter). */
export function timeText(time, format = (value) => String(value)) {
    const [hour, minute] = hm(time).split(':');
    if (hour === undefined || minute === undefined) return '';
    const two = (value) => `${Number(value) < 10 ? format(0) : ''}${format(Number(value))}`;

    return `${two(hour)}:${two(minute)}`;
}

/** "08:00–08:45". */
export function rangeText(start, end, format) {
    return `${timeText(start, format)}–${timeText(end, format)}`;
}

/** The end of a period that has none: its start plus the default length ('' when it would pass midnight). */
export function defaultEnd(start, minutes) {
    if (!/^\d{2}:\d{2}$/.test(hm(start))) return '';
    const [hour, minute] = hm(start).split(':').map(Number);
    const total = hour * 60 + minute + Number(minutes || 0);
    if (total >= 24 * 60) return '';

    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
}

/** The days to show: the routine's own, in week order. */
export function orderedDays(days, order) {
    return (order ?? []).filter((day) => (days ?? []).includes(day));
}

export const timeKey = (slot) => `${hm(slot.starts_at)}-${hm(slot.ends_at)}`;
export const periodKey = (slot) => slot.period_id;
export const cellKey = (day, rowKey) => `${day}|${rowKey}`;

/** Rows of a grid from a bell schedule's periods (breaks are bands). */
export function rowsFromPeriods(periods) {
    return [...(periods ?? [])].sort((a, b) => a.number - b.number).map((period) => ({
        key: period.id, label: period.name, starts_at: hm(period.starts_at), ends_at: hm(period.ends_at), is_break: !!period.is_break,
    }));
}

/** Rows of a grid from classes alone (a teacher's or a room's week): one row for each distinct time. */
export function rowsFromSlots(slots) {
    const seen = new Map();
    (slots ?? []).forEach((slot) => {
        const key = timeKey(slot);
        if (!seen.has(key)) seen.set(key, { key, label: null, starts_at: hm(slot.starts_at), ends_at: hm(slot.ends_at), is_break: false });
    });

    return [...seen.values()].sort((a, b) => a.starts_at.localeCompare(b.starts_at) || a.ends_at.localeCompare(b.ends_at));
}

/** The classes in one cell (a section can have several: groups of a split class). */
export function slotsIn(slots, day, row, keyOf = periodKey) {
    return (slots ?? []).filter((slot) => slot.day === day && keyOf(slot) === row.key);
}

/** The day a screen opens on: today when it is a day shown, else the first. */
export function openingDay(days, today) {
    return (days ?? []).includes(today) ? today : (days ?? [])[0] ?? '';
}

/** The clashes of a failed save or a check, as the messages to show (the server translates them). */
export function clashMessages(source) {
    const list = source?.data?.clashes ?? source?.clashes ?? [];

    return [...new Set(list.map((clash) => clash.message).filter(Boolean))];
}

/** Whether a class may be dropped on this cell: not on a break, and not on its own cell. */
export function canDropOn(slot, day, row) {
    return !row.is_break && !(slot.day === day && slot.period_id === row.key);
}

/** The routine's status -> badge tone. */
export function statusTone(status) {
    return { draft: 'warn', published: 'ok' }[status] ?? 'neutral';
}

/** A fresh idempotency key for a write. */
export function newOpId() {
    return globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

/** A blank period row for the bell form: the next number, starting where the last one ended. */
export function nextPeriod(periods, minutes) {
    const last = periods[periods.length - 1];
    const start = last ? (last.ends_at ? hm(last.ends_at) : defaultEnd(last.starts_at, minutes)) : '08:00';

    return { id: null, number: (last?.number ?? 0) + 1, name: { en: '', bn: '' }, starts_at: start, ends_at: '', is_break: false };
}

/** The remembered section for an organization, if it is still one of the sections. */
export function pickRemembered(sections, remembered) {
    return (sections ?? []).some((section) => section.id === remembered) ? remembered : '';
}
