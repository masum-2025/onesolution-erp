import { formatDate, formatMoney } from '@/lib/format';

/**
 * Merchandising helpers for the screens: status and milestone tones (colour
 * always with its word), dates, money, and the variants of a style as rows
 * of a quantity grid. The server works out every total and every state.
 */

export const INQUIRY_STATUSES = ['open', 'quoted', 'won', 'lost', 'cancelled'];
export const ORDER_STATUSES = ['draft', 'confirmed', 'in_production', 'shipped', 'cancelled'];
export const TNA_STATES = ['late', 'due', 'waiting', 'done'];

/** Tone of a status badge. */
export function statusTone(status) {
    return {
        open: 'brand', quoted: 'warn', won: 'ok', lost: 'bad', cancelled: 'neutral',
        draft: 'neutral', submitted: 'warn', approved: 'brand', sent: 'brand', accepted: 'ok', rejected: 'bad', superseded: 'neutral',
        confirmed: 'brand', in_production: 'warn', shipped: 'ok',
        pending: 'warn', applied: 'ok',
        late: 'bad', due: 'warn', waiting: 'neutral', done: 'ok',
    }[status] ?? 'neutral';
}

/** A date-only value ("2026-11-19") in the reader's language. */
export function day(value) {
    return value ? formatDate(`${value}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) : '—';
}

export function money(amount, currency) {
    return formatMoney({ amount, currency });
}

/**
 * Every variant of a style (all combinations of its attributes' values, in
 * the style's order) as {key, label, variant}; one row "" for a style
 * without attributes.
 */
export function variantsOf(style) {
    const axes = style?.variant_values ?? [];
    let rows = [{ values: [], variant: {} }];
    for (const axis of axes) {
        rows = rows.flatMap((row) => axis.values.map((value) => ({ values: [...row.values, value], variant: { ...row.variant, [axis.code]: value } })));
    }
    return rows.map((row) => ({ key: row.values.join('|'), label: row.values.join(' / ') || '—', variant: row.variant }));
}

/** Grid quantities (key -> whole number from CountInput) to the lines the API takes; empty cells left out. */
export function linesFrom(variants, quantities) {
    return variants
        .map((row) => ({ variant: row.variant, quantity: Number(quantities[row.key] ?? 0) }))
        .filter((line) => Number.isInteger(line.quantity) && line.quantity > 0);
}

/** Pieces of an order's lines (variant_key -> quantity) for the grid. */
export function quantitiesOf(lines) {
    return Object.fromEntries((lines ?? []).map((line) => [line.variant_key, line.quantity]));
}

/** The first message of a field's errors. */
export function firstError(errors, ...keys) {
    for (const key of keys) {
        if (errors?.[key]?.[0]) return errors[key][0];
    }
    return '';
}
