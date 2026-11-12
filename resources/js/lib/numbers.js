import { currencyDigits, decimalStringToMinor, minorToDecimalString } from '@/lib/format';

/**
 * Numbers people type, read the same way everywhere: Bangla or Latin
 * digits, thousands commas and spaces allowed. Every module uses these;
 * none keeps its own copy (a source test checks).
 */

const BANGLA = Object.fromEntries([...'০১২৩৪৫৬৭৮৯'].map((digit, index) => [digit, String(index)]));

/** Bangla digits as Latin ones, nothing else changed: "১২৫০ টাকা" -> "1250 টাকা". */
export function latinDigits(text) {
    return String(text ?? '').replace(/[০-৯]/g, (digit) => BANGLA[digit]);
}

/** Typed digits as plain Latin text: "১,২৫০.৫০" -> "1250.50", "৳1_500" -> "1500" (a leading currency sign and digit separators go). */
export function cleanNumber(text) {
    return latinDigits(text)
        .replace(/[,\s _']/g, '')
        .replace(/^\p{Sc}/u, '')
        .trim();
}

/** Typed money -> minor units of the currency; null unless an amount at or above zero with no finer part than the currency has. */
export function amountToMinor(text, currency) {
    const clean = cleanNumber(text);
    if (clean === '' || !/^\d+(\.\d+)?$/.test(clean)) return null;
    return decimalStringToMinor(clean, currencyDigits(currency));
}

/** Minor units -> the text a money field shows ("" for none). */
export function minorToText(minor, currency) {
    return minor === null || minor === undefined ? '' : minorToDecimalString(minor, currencyDigits(currency));
}

/** A typed whole number (Bangla digits fine, "১,০০০" too) within min..max, or null: "১২" -> 12, "1.5" -> null. */
export function wholeNumber(text, { min = 0, max = Number.MAX_SAFE_INTEGER } = {}) {
    const clean = cleanNumber(text);
    if (!/^\d{1,15}$/.test(clean)) return null;
    const value = Number(clean);
    return value >= min && value <= max ? value : null;
}
