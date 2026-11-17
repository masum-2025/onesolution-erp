import { enqueueOffline, offline } from '@/lib/offline';
import { latinDigits } from '@/lib/numbers';
import { readPref, writePref } from '@/lib/storage';
import { t } from '@/lib/i18n';

/** Most titles one "add" takes (the server's limit too). */
export const MAX_TITLES = 50;

/**
 * Titles typed one per line (or pasted from a list): blank lines, list
 * numbers and bullets dropped, spaces tidied, at most MAX_TITLES.
 */
export function splitTitles(text) {
    return String(text ?? '')
        .split(/\r?\n/)
        .map((line) => line.replace(/^\s*(?:[-*•]|[0-9০-৯]+[.)]|[a-zA-Z][.)])\s+/u, '').replace(/\s+/g, ' ').trim())
        .filter(Boolean)
        .slice(0, MAX_TITLES);
}

/**
 * Where a topic stands in a section: done, behind (past its planned end by
 * the rule), due (planned end reached), planned (days set) or none.
 */
export function topicState(plan, today) {
    if (!plan) return 'none';
    if (plan.done_on) return 'done';
    if (plan.behind) return 'behind';
    if (plan.planned_end && today && plan.planned_end <= today) return 'due';
    if (plan.planned_start) return 'planned';
    return 'none';
}

export const STATE_TONES = { done: 'ok', behind: 'bad', due: 'warn', planned: 'brand', none: 'neutral' };

/** A progress row's tone: behind is red, taught less than due is amber, otherwise green. */
export function progressTone(row) {
    if (!row || !row.topics) return 'neutral';
    if (row.behind > 0) return 'bad';
    if (row.done < row.due) return 'warn';
    return 'ok';
}

/** A YYYY-MM-DD typed with Bangla digits read as 0-9. */
export function latinDate(value) {
    return latinDigits(String(value ?? '')).trim();
}

/** The last section and subject (or class and subject) a page showed, kept in this browser only. */
export function remembered(key) {
    try {
        return JSON.parse(readPref(`lesson_plans.${key}`, '{}')) ?? {};
    } catch {
        return {};
    }
}

export function remember(key, value) {
    writePref(`lesson_plans.${key}`, JSON.stringify(value));
}

/**
 * Sends a tick now, or (no network, Offline mode on) keeps it on the phone
 * to sync later as lesson_plans.topics_done. Returns { sent, result }.
 */
export async function sendOrKeep(send, data) {
    if (globalThis.navigator?.onLine !== false) {
        try {
            return { sent: true, result: await send() };
        } catch (error) {
            if (error.code !== 'network') throw error;
        }
    }
    if (!offline.enabled) throw Object.assign(new Error(t('lesson_plans.offline.off')), { code: 'offline_off' });
    await enqueueOffline('lesson_plans.topics_done', 'create', data);

    return { sent: false };
}
