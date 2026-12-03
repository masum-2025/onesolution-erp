import { formatMoney, formatNumber } from '@/lib/format';
import { formatQuantity, milliToText, quantityToMilli as sharedQuantityToMilli } from '@/lib/quantities';

/**
 * Dealer sales helpers for the screens: status tones (colour always with its
 * word), money and basis points as text, and a field's first error.
 */

export const LIST_STATUSES = ['draft', 'pending', 'active', 'rejected', 'archived'];
export const REQUEST_STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];
export const ORDER_STATUSES = ['draft', 'pending_approval', 'confirmed', 'partly_delivered', 'delivered', 'rejected', 'cancelled'];
export const RETURN_STATUSES = ['pending', 'approved', 'rejected'];
export const RETURN_KINDS = ['return', 'damage'];

export function listTone(status) {
    return { draft: 'neutral', pending: 'warn', active: 'ok', rejected: 'bad', archived: 'neutral' }[status] ?? 'neutral';
}

export function orderTone(status) {
    return { draft: 'neutral', pending_approval: 'warn', confirmed: 'brand', partly_delivered: 'brand', delivered: 'ok', rejected: 'bad', cancelled: 'neutral' }[status] ?? 'neutral';
}

export function returnTone(status) {
    return { pending: 'warn', approved: 'ok', rejected: 'bad' }[status] ?? 'neutral';
}

/** "2.5" -> 2500 thousandths; null when not a quantity above zero with at most 3 decimals. */
export function quantityToMilli(text) {
    return sharedQuantityToMilli(text, { decimals: 3, aboveZero: true, wholeDigits: 9 });
}

/** Thousandths in the reader's digits ("—" for none). */
export const qty = (milli) => formatQuantity(milli);
export { milliToText };

/** quantity × price, rounded half up, as the server does (Orders::amount). */
export function lineAmount(quantityMilli, priceMinor) {
    return Math.floor((quantityMilli * priceMinor + 500) / 1000);
}

export const COLLECTION_STATUSES = ['received', 'deposited', 'cleared', 'bounced', 'cancelled'];
export const COLLECTION_METHODS = ['cash', 'cheque', 'mfs', 'bank_deposit'];
export const HEALTH_PARTS = ['payment_days', 'bounces', 'growth', 'returns', 'credit_use'];

export function collectionTone(status) {
    return { received: 'warn', deposited: 'brand', cleared: 'ok', bounced: 'bad', cancelled: 'neutral' }[status] ?? 'neutral';
}

/** A health score's tone against the warning line (colour always shown with the number). */
export function healthTone(score, warnBelow = 50) {
    if (score === null || score === undefined) return 'neutral';
    return score < warnBelow ? 'bad' : score < warnBelow + 20 ? 'warn' : 'ok';
}

/** An ageing bucket key ("current", "upto_30", "over_90") as words. */
export function bucketLabel(key, t) {
    const [kind, days] = key.split('_');
    if (key === 'current') return t('dealer_sales.ageing.current');
    return t(kind === 'over' ? 'dealer_sales.ageing.over' : 'dealer_sales.ageing.upto', { days });
}

export function requestTone(status) {
    return { pending: 'warn', approved: 'ok', rejected: 'bad', cancelled: 'neutral' }[status] ?? 'neutral';
}

/** Minor units as money text ("—" when there is none). */
export function money(amount, currency) {
    return amount === null || amount === undefined ? '—' : formatMoney({ amount, currency });
}

/** Basis points (1 % = 100) as a percent with up to two decimals. */
export function percent(bp) {
    return bp === null || bp === undefined ? '—' : `${formatNumber(bp / 100, { maximumFractionDigits: 2 })}%`;
}

/** The first message of a field's errors. */
export function firstError(errors, ...keys) {
    for (const key of keys) {
        if (errors?.[key]?.[0]) return errors[key][0];
    }
    return '';
}
