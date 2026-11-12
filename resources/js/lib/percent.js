import { cleanNumber } from './numbers';

/**
 * Percentages people type and read, kept as basis points (12.5% -> 1250),
 * the same way in every module (EB-11). Each module passes its own limits.
 */

/**
 * Typed percentage (Bangla digits too) -> basis points; null when it is not a
 * number at or above zero, has more than two decimals, has more whole digits
 * than wholeDigits (null: any), or is above max (null: no upper limit).
 * Nothing typed gives `empty`.
 */
export function percentToBp(text, { wholeDigits = 3, max = 10000, empty = null } = {}) {
    const clean = cleanNumber(text);
    if (clean === '') return empty;
    const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(clean);
    if (!match || (wholeDigits !== null && match[1].length > wholeDigits)) return null;
    const bp = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
    if (!Number.isSafeInteger(bp) || (max !== null && bp > max)) return null;
    return bp;
}

/** Basis points -> plain text ("12.5"), trailing zeros dropped; `empty` for none. */
export function bpToPercent(bp, empty = '') {
    if (bp === null || bp === undefined || bp === '') return empty;
    const value = Math.trunc(Number(bp));
    const sign = value < 0 ? '-' : '';
    const whole = Math.trunc(Math.abs(value) / 100);
    const fraction = String(Math.abs(value) % 100).padStart(2, '0').replace(/0+$/, '');
    return `${sign}${whole}${fraction ? `.${fraction}` : ''}`;
}
