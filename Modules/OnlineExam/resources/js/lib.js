import { cleanNumber } from '@/ui';
import { formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';

/** Marks kept in hundredths -> what people read ("2.5"), in their digits. */
export function marksText(centi) {
    if (centi === null || centi === undefined) return '—';
    return formatNumber(centi / 100, { maximumFractionDigits: 2 });
}

/** Typed marks ("2.5", "২.৫") -> hundredths, or null when it is not a number with up to two decimals. */
export function toCenti(text) {
    const clean = cleanNumber(text);
    if (!/^\d{1,6}(\.\d{1,2})?$/.test(clean)) return null;
    const [whole, part = ''] = clean.split('.');
    return Number(whole) * 100 + Number(part.padEnd(2, '0'));
}

/** Hundredths -> the text a marks field starts with ("2.5"). */
export function centiInput(centi) {
    if (centi === null || centi === undefined) return '';
    return String(centi / 100);
}

/** A name kept in several languages ({en, bn}) in the reader's language. */
export function nameOf(texts) {
    return texts ? textIn(texts) : '';
}

/** A test's status -> badge tone. */
export function testTone(status) {
    return { draft: 'neutral', published: 'ok', closed: 'brand' }[status] ?? 'neutral';
}

/** A try's status -> badge tone. */
export function attemptTone(status) {
    return { in_progress: 'brand', marking: 'warn', marked: 'ok' }[status] ?? 'neutral';
}

/** A test's state for the student -> badge tone. */
export function stateTone(state) {
    return { open: 'ok', in_progress: 'brand', upcoming: 'warn', done: 'neutral' }[state] ?? 'neutral';
}

/** An ISO moment -> the value a datetime-local field shows, in this device's clock. */
export function toLocalInput(iso) {
    if (!iso) return '';
    const date = new Date(iso);
    const pad = (value) => String(value).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** A datetime-local value -> ISO with this device's offset (the server keeps UTC). */
export function fromLocalInput(value) {
    return value ? new Date(value).toISOString() : null;
}

/** Seconds -> "mm:ss" or "h:mm:ss", in the reader's digits. */
export function clockText(seconds) {
    const left = Math.max(0, Math.floor(seconds));
    const h = Math.floor(left / 3600);
    const m = Math.floor((left % 3600) / 60);
    const s = left % 60;
    const two = (value) => formatNumber(value, { minimumIntegerDigits: 2, useGrouping: false });
    return h ? `${formatNumber(h)}:${two(m)}:${two(s)}` : `${two(m)}:${two(s)}`;
}
