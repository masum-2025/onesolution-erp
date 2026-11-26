import { t } from '@/lib/i18n';

/**
 * Dealer network helpers for the screens: status tones (colour always with
 * its word), the territory tree in reading order, and a field's first error.
 */

export const STATUSES = ['prospect', 'pending', 'active', 'suspended', 'closed'];

/** Steps that need a reason, and steps that are hard to undo (asked twice). */
export const REASON_STEPS = ['reject', 'suspend', 'close'];
export const DANGER_STEPS = ['suspend', 'close'];

export function statusTone(status) {
    return { prospect: 'neutral', pending: 'warn', active: 'ok', suspended: 'bad', closed: 'neutral' }[status] ?? 'neutral';
}

/**
 * Territories in tree order (parents first, children below them, A to Z),
 * each with its depth from the top, so a list can indent it.
 */
export function treeOrder(territories) {
    const children = new Map();
    for (const row of territories) {
        const key = row.parent_id ?? '';
        if (!children.has(key)) children.set(key, []);
        children.get(key).push(row);
    }
    for (const list of children.values()) list.sort((a, b) => a.code.localeCompare(b.code));
    const ids = new Set(territories.map((row) => row.id));
    const out = [];
    const walk = (key, depth) => {
        for (const row of children.get(key) ?? []) {
            out.push({ ...row, depth });
            walk(row.id, depth + 1);
        }
    };
    walk('', 0);
    // Territories whose parent the person cannot see start at the top.
    for (const row of territories) {
        if (row.parent_id && !ids.has(row.parent_id) && !out.some((seen) => seen.id === row.id)) {
            out.push({ ...row, depth: 0 });
            walk(row.id, 1);
        }
    }
    return out;
}

/**
 * A registration field's label: the text for a known field (trade licence,
 * TIN, BIN …), else the field's own key in words (a country's new field
 * shows sensibly before its text is added).
 */
export function registrationLabel(key) {
    const label = t(`dealer_network.registration.${key}`);
    return label === `dealer_network.registration.${key}` ? key.replaceAll('_', ' ').toUpperCase() : label;
}

/** The first message of a field's errors. */
export function firstError(errors, ...keys) {
    for (const key of keys) {
        if (errors?.[key]?.[0]) return errors[key][0];
    }
    return '';
}
