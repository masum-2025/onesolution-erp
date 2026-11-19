import { formatDate } from '@/lib/format';
import { formatQuantity, milliToText, quantityToMilli } from '@/lib/quantities';
import { bpToPercent, percentToBp } from '@/lib/percent';

// Shared helpers, passed on so this module's screens import them from one place.
export { bpToPercent, formatQuantity, milliToText, percentToBp, quantityToMilli };

/**
 * Production planning helpers for the screens: status and ship-state tones
 * (colour always with its word), dates, a day's load as a tone, the days
 * between two dates, and standard minutes for reading.
 */

export const PLAN_STATUSES = ['draft', 'firm', 'done', 'cancelled'];
export const DAY_KINDS = ['closed', 'short', 'overtime'];

/** Tone of a plan status, ship state or day kind. */
export function statusTone(status) {
    return {
        draft: 'neutral', firm: 'brand', done: 'ok', cancelled: 'neutral',
        ok: 'ok', tight: 'warn', late: 'bad',
        closed: 'bad', short: 'warn', overtime: 'brand',
    }[status] ?? 'neutral';
}

/** A day's load (basis points of its capacity) as a tone: free, busy, full, over; none = no work that day. */
export function loadTone(loadBp) {
    if (loadBp === null || loadBp === undefined) return 'none';
    if (loadBp > 10000) return 'over';
    if (loadBp >= 9500) return 'full';
    if (loadBp > 0) return 'busy';
    return 'free';
}

/** A date-only value ("2026-11-23") in the reader's language. */
export function day(value, style = 'medium') {
    return value ? formatDate(`${value}T00:00:00Z`, { dateStyle: style, timeZone: 'UTC' }) : '—';
}

/** Short weekday and day of month for a board column ("Mon 23"). */
export function dayHead(value) {
    return value ? formatDate(`${value}T00:00:00Z`, { weekday: 'short', day: 'numeric', timeZone: 'UTC' }) : '';
}

/** ISO day of the week of a date-only value (1 = Monday … 7 = Sunday). */
export function isoWeekday(value) {
    const weekday = new Date(`${value}T00:00:00Z`).getUTCDay();
    return weekday === 0 ? 7 : weekday;
}

/** A date-only value moved by some days. */
export function addDays(value, days) {
    const date = new Date(`${value}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);
    return date.toISOString().slice(0, 10);
}

/** Every date-only value from one day to another, both included. */
export function daysBetween(from, to) {
    const out = [];
    for (let current = from; current <= to && out.length < 400; current = addDays(current, 1)) out.push(current);
    return out;
}

/** Thousandths of standard minutes as whole minutes for reading (5,760,000 -> 5760). */
export function standardMinutes(milli) {
    return Math.floor((milli || 0) / 1000);
}

/** The first message of a field's errors. */
export function firstError(errors, ...keys) {
    for (const key of keys) {
        if (errors?.[key]?.[0]) return errors[key][0];
    }
    return '';
}
