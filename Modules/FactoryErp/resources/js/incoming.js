import { formatDecimal } from '@/lib/format';

/**
 * Incoming inspection helpers for the screens: the same 4-point arithmetic
 * the server uses (to preview while tapping; the server's numbers are
 * kept), and how points and decisions are shown.
 */

/** Points per 100 square yards or metres ×100, for widths and lengths ×1000 (as IncomingQuality::pointsPer100Bp). */
const AREA_FACTOR = { sq_yd: 360_000_000_000n, sq_m: 1_000_000_000_000n };

export function pointsPer100Bp(points, widthMilli, lengthMilli, basis) {
    const area = BigInt(widthMilli || 0) * BigInt(lengthMilli || 0);
    if (area <= 0n) return null;
    return Number((BigInt(points) * AREA_FACTOR[basis] + area / 2n) / area);
}

/** Points of a roll's defect rows: 1 × p1 + 2 × p2 + 3 × p3 + 4 × p4. */
export function rollPoints(defects) {
    return Object.values(defects).reduce((sum, row) => sum + row.p1 + 2 * row.p2 + 3 * row.p3 + 4 * row.p4, 0);
}

/** 1820 -> "18.20" in the reader's digits. */
export function per100(bp) {
    if (bp === null || bp === undefined) return '—';
    return formatDecimal(`${Math.floor(bp / 100)}.${String(bp % 100).padStart(2, '0')}`);
}

export function decisionTone(decision) {
    return { accept: 'ok', deviation: 'warn', hold: 'warn', reject: 'bad' }[decision] ?? 'brand';
}

/** Rolls a 4-point inspection should look at (the rule's share, at least one; as IncomingQuality::rollsDue). */
export function rollsDue(lotSize, percent) {
    return Math.min(lotSize, Math.max(1, Math.ceil((lotSize * percent) / 100)));
}
