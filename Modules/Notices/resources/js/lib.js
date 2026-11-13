/** Helpers of the notice screens: plain functions, no Vue, so they are easy to test. */

// Same characters the server counts as plain SMS text (App\Platform\Notifications\Services\SmsText).
const GSM = /^[\n\r -~£¥èéùìòÇØøÅåÆæßÉÄÖÑÜ§¿äöñüà¡€]*$/u;

export const isUnicode = (text) => !GSM.test(String(text ?? ''));

/**
 * SMS length of a text, as the server counts it: plain text 160 (153 per
 * part when split); anything else, Bangla included, 70 (67 per part).
 * Nothing written: 0 parts (the server counts 1 for an empty text).
 */
export function smsParts(text) {
    const value = String(text ?? '');
    const chars = [...value].length;
    const unicode = isUnicode(value);
    const [single, part] = unicode ? [70, 67] : [160, 153];

    return { chars, unicode, parts: chars === 0 ? 0 : chars <= single ? 1 : Math.ceil(chars / part), limit: chars <= single ? single : part };
}

/** What the server sends as one SMS: "Title: body" (just the body without a title). */
export const smsText = (title, body) => (String(title ?? '').trim() === '' ? String(body ?? '') : `${title}: ${body}`);

/** Puts {field} into a text at the cursor (or the end); returns the new text and where the cursor goes. */
export function insertField(text, field, start = null, end = null) {
    const value = String(text ?? '');
    const token = `{${field}}`;
    const from = Math.min(Math.max(start ?? value.length, 0), value.length);
    const to = Math.min(Math.max(end ?? from, from), value.length);

    return { text: value.slice(0, from) + token + value.slice(to), cursor: from + token.length };
}

/**
 * The audience as the API takes it: only the parts with something in them.
 * Staff: null (not chosen), or { role_ids } ([] is every staff member).
 */
export function audiencePayload({ staff = null, people = [], education = null } = {}) {
    const audience = {};
    if (staff) audience.staff = (staff.role_ids ?? []).length ? { role_ids: [...staff.role_ids] } : {};
    if (people?.length) audience.people = [...people];
    if (education?.session_id) {
        audience.education = { session_id: education.session_id, who: education.who || 'both' };
        if (education.level_ids?.length) audience.education.level_ids = [...education.level_ids];
        if (education.section_ids?.length) audience.education.section_ids = [...education.section_ids];
    }

    return audience;
}

/** The form's audience back from a saved notice. */
export function audienceForm(audience) {
    return {
        staff: audience?.staff ? { role_ids: audience.staff.role_ids ?? [] } : null,
        people: audience?.people ?? [],
        education: audience?.education ? { level_ids: [], section_ids: [], ...audience.education } : null,
    };
}

export const hasAudience = (audience) => Object.keys(audiencePayload(audience)).length > 0;

/** A 26-letter sortable id for one save: a double click or a retry never makes a second notice. */
export function newUlid(now = Date.now(), random = (n) => crypto.getRandomValues(new Uint8Array(n))) {
    const alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    let time = now;
    let head = '';
    for (let i = 0; i < 10; i++) {
        head = alphabet[time % 32] + head;
        time = Math.floor(time / 32);
    }

    return head + Array.from(random(16), (byte) => alphabet[byte % 32]).join('');
}

export const STATUS_TONES = { draft: 'neutral', scheduled: 'warn', sending: 'brand', sent: 'ok', cancelled: 'bad' };

/** Only a draft can change; a scheduled notice can be cancelled. */
export const canEdit = (notice) => notice?.status === 'draft';
export const canCancel = (notice) => notice?.status === 'scheduled';

/** A "datetime-local" value ("2026-11-20T09:30") as the ISO time the API takes; '' when empty. */
export function toIso(local) {
    if (!local) return '';
    const date = new Date(local);

    return Number.isNaN(date.getTime()) ? '' : date.toISOString();
}

/** An ISO time as a "datetime-local" value in the browser's time zone; '' when empty. */
export function toLocalInput(iso) {
    if (!iso) return '';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '';
    const two = (value) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}T${two(date.getHours())}:${two(date.getMinutes())}`;
}
