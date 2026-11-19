import { currencyDigits, decimalStringToMinor, formatDate, formatMoney, minorToDecimalString } from '@/lib/format';
import { cleanNumber } from '@/lib/numbers';
import { formatQuantity, milliToText, quantityToMilli } from '@/lib/quantities';
import { bpToPercent, percentToBp } from '@/lib/percent';

// Shared helpers, passed on so this module's screens import them from one place.
export { bpToPercent, formatQuantity, milliToText, percentToBp, quantityToMilli };

/**
 * Product development helpers for the screens: status tones (colour always
 * with its word), dates, money, the cost per minute typed in the currency
 * (kept in thousandths of its minor unit), and a preview of a cost sheet
 * worked out the same way the server does (the server's numbers are the
 * ones saved).
 */

export const SAMPLE_STATUSES = ['requested', 'in_work', 'sent', 'approved', 'rejected', 'cancelled'];
export const SHEET_STATUSES = ['draft', 'submitted', 'approved', 'superseded'];
export const FILE_KINDS = ['sketch', 'spec', 'artwork', 'pattern', 'other'];
export const LINE_KINDS = ['material', 'fixed', 'percent'];

/** Tone of a status or state badge. */
export function statusTone(status) {
    return {
        requested: 'neutral', in_work: 'brand', sent: 'warn', approved: 'ok', rejected: 'bad', cancelled: 'neutral',
        draft: 'neutral', submitted: 'warn', superseded: 'neutral', released: 'ok',
        late: 'bad', due: 'warn', open: 'neutral',
    }[status] ?? 'neutral';
}

/** A date-only value ("2026-11-19") in the reader's language. */
export function day(value) {
    return value ? formatDate(`${value}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) : '—';
}

export function money(amount, currency) {
    return amount === null || amount === undefined ? '—' : formatMoney({ amount, currency });
}

/** Cost per minute (thousandths of the minor unit) as text in the currency: 6500 USD -> "0.065". */
export function cpmToText(milli, currency) {
    if (milli === null || milli === undefined) return '';
    return minorToDecimalString(milli, currencyDigits(currency) + 3).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
}

/** Typed cost per minute in the currency -> thousandths of its minor unit; null when not a number. */
export function textToCpm(text, currency) {
    const clean = cleanNumber(text);
    if (clean === '') return 0;
    if (!/^\d+(\.\d+)?$/.test(clean)) return null;
    return decimalStringToMinor(clean, currencyDigits(currency) + 3);
}

/** Half up, never negative (the server's rounding). */
const divide = (top, bottom) => Math.floor((top + Math.floor(bottom / 2)) / bottom);

/**
 * The totals of a sheet being edited (as CostSheets::compute on the server).
 *
 * @param {{per_pieces: number, smv_milli: number, cost_per_minute_milli: number, overhead_bp: number, profit_bp: number}} sheet
 * @param {Array<{kind: string, consumption_milli?: number, wastage_bp?: number, unit_price_minor?: number, amount_minor?: number, rate_bp?: number}>} lines
 */
export function previewTotals(sheet, lines) {
    let material = 0;
    let fixed = 0;
    const amounts = lines.map((line) => {
        if (line.kind === 'material') {
            const quantity = divide((line.consumption_milli || 0) * (10000 + (line.wastage_bp || 0)), 10000);
            const amount = divide(quantity * (line.unit_price_minor || 0), 1000);
            material += amount;
            return amount;
        }
        if (line.kind === 'fixed') fixed += line.amount_minor || 0;
        return line.kind === 'fixed' ? (line.amount_minor || 0) : 0;
    });
    const labour = divide((sheet.smv_milli || 0) * (sheet.per_pieces || 1) * (sheet.cost_per_minute_milli || 0), 1000000);
    const base = material + labour + fixed;
    let percent = 0;
    lines.forEach((line, index) => {
        if (line.kind === 'percent') {
            amounts[index] = divide(base * (line.rate_bp || 0), 10000);
            percent += amounts[index];
        }
    });
    const subtotal = base + percent;
    const overhead = divide(subtotal * (sheet.overhead_bp || 0), 10000);
    const total = subtotal + overhead;
    const profit = divide(total * (sheet.profit_bp || 0), 10000);
    return {
        amounts, material_minor: material, labour_minor: labour, other_minor: fixed + percent, overhead_minor: overhead,
        total_cost_minor: total, profit_minor: profit, price_minor: total + profit, piece_price_minor: divide(total + profit, Math.max(1, sheet.per_pieces || 1)),
    };
}

/** File size for reading: "240 KB", "1.2 MB". */
export function fileSize(bytes) {
    if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** The first message of a field's errors. */
export function firstError(errors, ...keys) {
    for (const key of keys) {
        if (errors?.[key]?.[0]) return errors[key][0];
    }
    return '';
}
