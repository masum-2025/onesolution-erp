import { formatQuantity, milliToText, quantityToMilli } from '@/lib/quantities';
import { formatDate } from '@/lib/format';

export { formatQuantity, milliToText, quantityToMilli };

/**
 * Purchasing helpers for the screens: status tones, dates, and quantities
 * typed as text (Bangla digits understood, no more decimals than the unit
 * allows) to integer thousandths. The server works out every total.
 */

export const REQUISITION_STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'ordered', 'closed', 'cancelled'];
export const RFQ_STATUSES = ['open', 'awarded', 'cancelled'];
export const ORDER_STATUSES = ['draft', 'submitted', 'approved', 'sent', 'partly_received', 'received', 'closed', 'cancelled'];

/** Tone of a status badge (colour plus its word, never colour alone). */
export function statusTone(status) {
    return {
        draft: 'neutral', submitted: 'warn', approved: 'brand', rejected: 'bad', ordered: 'ok', closed: 'neutral', cancelled: 'neutral',
        open: 'brand', awarded: 'ok', sent: 'brand', partly_received: 'warn', received: 'ok',
    }[status] ?? 'neutral';
}

/** A date-only value ("2026-11-19") in the reader's language. */
export function day(value) {
    return value ? formatDate(`${value}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) : '—';
}

/** Typed quantity -> thousandths above zero; null when not a number or with too many decimals. */
export function toMilli(text, decimals = 3) {
    return quantityToMilli(text, { decimals, aboveZero: true });
}

/** Typed quantity -> thousandths, zero allowed (what came in may be nothing). */
export function toMilliOrZero(text, decimals = 3) {
    if (String(text ?? '').trim() === '') return 0;
    return quantityToMilli(text, { decimals });
}

/** The unit's decimals for an item, from the lookups. */
export function decimalsOf(lookups, itemId) {
    const item = (lookups?.items ?? []).find((row) => row.id === itemId);
    return item ? (lookups.units?.[item.unit_id]?.decimals ?? 0) : 3;
}

/** The unit's name for an item, from the lookups. */
export function unitNameOf(lookups, itemId) {
    const item = (lookups?.items ?? []).find((row) => row.id === itemId);
    return item ? (lookups.units?.[item.unit_id]?.name ?? '') : '';
}

/** The first message of a field's errors (server or form). */
export function firstError(errors, ...keys) {
    for (const key of keys) {
        if (errors?.[key]?.[0]) return errors[key][0];
    }
    return '';
}
