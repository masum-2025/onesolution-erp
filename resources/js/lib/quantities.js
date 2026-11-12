import { decimalStringToMinor, formatNumber, minorToDecimalString } from './format';
import { cleanNumber } from './numbers';

/**
 * Quantities people type and read, kept as thousandths (2.5 -> 2500), the
 * same way in every module (EB-10). Each module passes its own limits.
 */

/**
 * Typed quantity (Bangla digits too) -> thousandths; null when it is not a number,
 * has more decimals than allowed, is below zero (unless signed), is zero when
 * aboveZero, or has more whole digits than wholeDigits.
 */
export function quantityToMilli(text, { decimals = 3, signed = false, aboveZero = false, wholeDigits = null } = {}) {
    const clean = cleanNumber(text);
    const match = clean.match(/^(-)?(\d+)(?:\.(\d+))?$/);
    if (!match || (match[1] && !signed)) return null;
    if ((match[3] ?? '').length > decimals) return null;
    if (wholeDigits !== null && match[2].length > wholeDigits) return null;
    const milli = decimalStringToMinor(clean, 3);
    if (milli === null || (aboveZero && milli <= 0)) return null;
    return milli;
}

/** Thousandths -> plain text ("12.5"), trailing zeros dropped; "" for none. */
export function milliToText(milli) {
    if (milli === null || milli === undefined) return '';
    return minorToDecimalString(milli, 3).replace(/\.?0+$/, '');
}

/** Thousandths in the reader's digits ("১২.৫"); `empty` when there is none. */
export function formatQuantity(milli, empty = '—') {
    if (milli === null || milli === undefined) return empty;
    return milliToText(milli).replace(/\d/g, (digit) => formatNumber(Number(digit)));
}
