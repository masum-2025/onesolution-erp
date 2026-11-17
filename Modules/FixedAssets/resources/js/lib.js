import { enqueueOffline, offline } from '@/lib/offline';
import { t } from '@/lib/i18n';
import { localeTag } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { cleanNumber } from '@/lib/numbers';

/** A name kept in several languages ({en, bn}) in the reader's language. */
export function nameOf(texts) {
    return texts ? textIn(texts) : '';
}

/** An asset's state -> badge tone. */
export function statusTone(status) {
    return { in_use: 'brand', in_store: 'ok', under_repair: 'warn', disposed: 'neutral' }[status] ?? 'neutral';
}

export function conditionTone(condition) {
    return { good: 'ok', fair: 'warn', poor: 'bad' }[condition] ?? 'neutral';
}

export function disposalTone(status) {
    return { pending: 'warn', approved: 'ok', rejected: 'neutral' }[status] ?? 'neutral';
}

/**
 * A refused form as field messages: the validation errors, or the one field
 * a business error names (a taken tag, a cost under the threshold); null
 * when it names no field (the caller shows the message instead).
 */
export function fieldErrors(error) {
    if (error?.errors && Object.keys(error.errors).length) return error.errors;
    if (error?.data?.field) return { [error.data.field]: [error.message] };
    return null;
}

/** How far through its value an asset is: 0..100 (what is lost of what can be lost). */
export function wornPercent(asset) {
    const base = (asset?.cost_minor ?? 0) - (asset?.residual_minor ?? 0);
    if (base <= 0) return 0;
    return Math.max(0, Math.min(100, Math.round(((asset.accumulated_minor ?? 0) / base) * 100)));
}

/** A scanned QR ("asset:FA-00001") or a typed tag, tidied as the server reads it. */
export function cleanTag(text) {
    return String(text ?? '').trim().replace(/^asset:/i, '').toUpperCase().slice(0, 30);
}

/** The months that can be posted: the last `count` finished months, newest first ("YYYY-MM"). */
export function closedMonths(today, count = 12) {
    const [year, month] = String(today || '').split('-').map(Number);
    if (!year || !month) return [];
    const out = [];
    for (let back = 1; back <= count; back++) {
        const date = new Date(Date.UTC(year, month - 1 - back, 1));
        out.push(`${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}`);
    }
    return out;
}

/** "2026-09" as the reader says it ("September 2026", "সেপ্টেম্বর ২০২৬"). */
export function monthText(period) {
    const [year, month] = String(period || '').split('-').map(Number);
    if (!year || !month) return period ?? '';
    return new Intl.DateTimeFormat(localeTag(), { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(year, month - 1, 1)));
}

/** Yearly rate in basis points <-> a percent typed by a person ("২০" -> 2000). */
export function percentToBp(text) {
    const value = Number(cleanNumber(text));
    return Number.isFinite(value) && value > 0 ? Math.round(value * 100) : null;
}

export function bpToPercent(bp) {
    return bp ? String(bp / 100) : '';
}

/**
 * Sends a hand-over or return now, or (no network, Offline mode on) keeps it
 * on the phone as a fixed_assets.handover record to sync later: the tag and
 * the person's id or typed name only. Returns { sent: true, result } or { sent: false }.
 */
export async function sendOrKeep(send, data) {
    if (globalThis.navigator?.onLine !== false) {
        try {
            return { sent: true, result: await send() };
        } catch (error) {
            if (error.code !== 'network') throw error;
        }
    }
    if (!offline.enabled) throw Object.assign(new Error(t('fixed_assets.handover.offline_off')), { code: 'offline_off' });
    await enqueueOffline('fixed_assets.handover', 'create', data);

    return { sent: false };
}
