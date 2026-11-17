import { textIn } from '@/lib/texts';

/** A name kept in several languages ({en, bn}) in the reader's language. */
export function nameOf(texts) {
    return texts ? textIn(texts) : '';
}

/** An award's state -> badge tone. */
export function statusTone(status) {
    return { approved: 'ok', pending: 'warn', rejected: 'neutral', cancelled: 'neutral' }[status] ?? 'neutral';
}

/**
 * A refused form as field messages: the validation errors, or the one field
 * a business error names (a person not here, consent missing); null when it
 * names no field (the caller shows the message instead).
 */
export function fieldErrors(error) {
    if (error?.errors && Object.keys(error.errors).length) return error.errors;
    if (error?.data?.field) return { [error.data.field]: [error.message] };
    return null;
}

/**
 * The people picked for one giving, each once: a student or employee by id,
 * anyone else by the typed name (the same name twice, in any case, once).
 */
export function addPerson(list, person) {
    const key = (item) => (item.id ? `${item.type}:${item.id}` : `other:${String(item.name ?? '').trim().toLowerCase()}`);
    if (!person || (!person.id && !String(person.name ?? '').trim())) return list;
    if (list.some((item) => key(item) === key(person))) return list;

    return [...list, { type: person.type, id: person.id ?? null, name: String(person.name ?? '').trim(), code: person.code ?? null }];
}

/** The body the server takes for the people: id for a known person, name for anyone else. */
export function recipientsBody(list) {
    return list.map((item) => (item.type === 'other' ? { type: 'other', name: item.name } : { type: item.type, id: item.id }));
}

/** The current year's first and last day ("2026-01-01", "2026-12-31") from today's date. */
export function yearRange(today) {
    const year = String(today || '').slice(0, 4);
    return /^\d{4}$/.test(year) ? { from: `${year}-01-01`, to: `${year}-12-31` } : { from: '', to: '' };
}
