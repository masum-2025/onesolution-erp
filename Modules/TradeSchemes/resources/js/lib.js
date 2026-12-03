import { formatMoney, formatNumber } from '@/lib/format';
import { formatQuantity, milliToText, quantityToMilli } from '@/lib/quantities';

/**
 * Trade schemes helpers for the screens: status tones (colour always with
 * its word), money, percents and quantities as text, typed percents and
 * quantities read through the shared helpers, and a field's first error.
 */

export function schemeTone(status) {
    return { draft: 'neutral', pending: 'warn', active: 'ok', rejected: 'bad', ended: 'neutral' }[status] ?? 'neutral';
}

export function budgetTone(status) {
    return { active: 'ok', closed: 'neutral' }[status] ?? 'neutral';
}

/** Targets and commission plans share the scheme life-cycle (a target closes instead of ending). */
export function targetTone(status) {
    return { draft: 'neutral', pending: 'warn', active: 'ok', rejected: 'bad', closed: 'neutral', ended: 'neutral' }[status] ?? 'neutral';
}

export function runTone(status) {
    return { draft: 'neutral', pending: 'warn', approved: 'ok', rejected: 'bad' }[status] ?? 'neutral';
}

export function claimTone(status) {
    return { pending: 'warn', approved: 'brand', rejected: 'bad', settled: 'ok' }[status] ?? 'neutral';
}

/** How far a target has got (basis points) as a tone: reached ok, half way warn, below bad. */
export function reachedTone(bp) {
    return bp >= 10000 ? 'ok' : bp >= 5000 ? 'warn' : 'bad';
}

/** A target amount as text: money for a value target, a quantity for a quantity target. */
export function targetAmount(amount, basis, currency) {
    return basis === 'value' ? money(amount, currency) : qty(amount);
}

/** How much of a budget is used (basis points) as a tone: over 100 % bad, over 80 % warn. */
export function usedTone(bp) {
    return bp > 10000 ? 'bad' : bp >= 8000 ? 'warn' : 'ok';
}

/** Minor units as money text ("—" when there is none). */
export function money(amount, currency) {
    return amount === null || amount === undefined ? '—' : formatMoney({ amount, currency });
}

/** Basis points (1 % = 100) as a percent with up to two decimals. */
export function percent(bp) {
    return bp === null || bp === undefined ? '—' : `${formatNumber(bp / 100, { maximumFractionDigits: 2 })}%`;
}

/** "2.5" (percent) -> 250 basis points; null when not above zero, over 100 or more than 2 decimals. */
export function percentToBp(text) {
    const milli = quantityToMilli(text, { decimals: 2, aboveZero: true, wholeDigits: 3 });
    if (milli === null || milli > 100000) return null;
    return milli / 10;
}

/** Basis points as typed text ("2.5"); empty for none. */
export function bpToText(bp) {
    return bp === null || bp === undefined ? '' : milliToText(bp * 10);
}

/** "2.5" -> 2500 thousandths; null when not a quantity above zero with at most 3 decimals. */
export function toMilli(text) {
    return quantityToMilli(text, { decimals: 3, aboveZero: true, wholeDigits: 9 });
}

/** Thousandths in the reader's digits ("—" for none). */
export const qty = (milli) => formatQuantity(milli);
export { milliToText };

/** The first message of a field's errors. */
export function firstError(errors, ...keys) {
    for (const key of keys) {
        if (errors?.[key]?.[0]) return errors[key][0];
    }
    return '';
}
