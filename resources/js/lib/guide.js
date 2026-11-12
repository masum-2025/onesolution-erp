import { has, t } from '@/lib/i18n';
import { readPref, writePref } from '@/lib/storage';

/*
 * The "How to" guide of a page, read from its translation keys (each a plain
 * string, so partners and companies can reword it in the language editor):
 *
 *   <module>.guide.<page>.title
 *   <module>.guide.<page>.steps.1 … steps.9
 *   <module>.guide.<page>.tips.1 …       (optional)
 *   <module>.guide.<page>.mistakes.1 …   (optional)
 *   <module>.guide.<page>.settings       (optional: where this page's settings live)
 *
 * A page without a title and a first step has no guide (no button, never raw keys).
 *
 * A step shared by many pages is written once in core.guide_steps.<name> and used by
 * reference: a step whose text is "@core.guide_steps.<name>" shows that shared text.
 * Only that namespace can be referenced; an unknown reference is shown as written.
 */

export const MAX_ITEMS = 9;

const SHARED_STEP = /^@(core\.guide_steps\.[a-z_]+)$/;

export function guideText(key) {
    const text = t(key);
    const shared = typeof text === 'string' ? text.trim().match(SHARED_STEP) : null;
    return shared && has(shared[1]) ? t(shared[1]) : text;
}

function list(key) {
    const items = [];
    for (let i = 1; i <= MAX_ITEMS && has(`${key}.${i}`); i++) items.push(guideText(`${key}.${i}`));
    return items;
}

export function hasGuide(key) {
    return !!key && has(`${key}.title`) && has(`${key}.steps.1`);
}

export function guideContent(key) {
    if (!hasGuide(key)) return null;
    return {
        title: t(`${key}.title`),
        steps: list(`${key}.steps`),
        tips: list(`${key}.tips`),
        mistakes: list(`${key}.mistakes`),
        settings: has(`${key}.settings`) ? t(`${key}.settings`) : '',
    };
}

/** Only https links (a partner's video), never javascript: or plain http. */
export function safeVideo(url) {
    if (typeof url !== 'string') return null;
    try {
        return new URL(url).protocol === 'https:' ? url : null;
    } catch {
        return null;
    }
}

// Browser-only conveniences: the button pulses until this page's guide was opened once,
// and "Don't show again" stops the pulse on every page.
export function guideSeen(key) {
    return readPref('guide.quiet') === '1' || readPref(`guide.seen.${key}`) === '1';
}

export function markGuideSeen(key) {
    writePref(`guide.seen.${key}`, '1');
}

export function quietGuides() {
    writePref('guide.quiet', '1');
}
