import { describe, expect, it } from 'vitest';
import {
    audienceForm, audiencePayload, canCancel, canEdit, hasAudience, insertField, isUnicode, newUlid, smsParts, smsText, toIso, toLocalInput,
} from '../../Modules/Notices/resources/js/lib';
import en from '../../Modules/Notices/resources/js/locales/en/notices.json';
import bn from '../../Modules/Notices/resources/js/locales/bn/notices.json';

function keys(object, prefix = '') {
    return Object.entries(object).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]));
}

describe('notices', () => {
    it('counts SMS parts of plain text: 160 one, 153 per part after', () => {
        expect(smsParts('')).toMatchObject({ chars: 0, parts: 0 });
        expect(smsParts('Hello')).toMatchObject({ chars: 5, parts: 1, unicode: false });
        expect(smsParts('a'.repeat(160)).parts).toBe(1);
        expect(smsParts('a'.repeat(161)).parts).toBe(2);
        expect(smsParts('a'.repeat(306)).parts).toBe(2);
        expect(smsParts('a'.repeat(307)).parts).toBe(3);
    });

    it('counts Bangla and other Unicode text: 70 one, 67 per part after', () => {
        expect(isUnicode('আপনার ফি বাকি')).toBe(true);
        expect(isUnicode('Fee due £5 é')).toBe(false);
        expect(smsParts('ক'.repeat(70))).toMatchObject({ parts: 1, unicode: true });
        expect(smsParts('ক'.repeat(71)).parts).toBe(2);
        expect(smsParts('ক'.repeat(134)).parts).toBe(2);
        expect(smsParts('ক'.repeat(135)).parts).toBe(3);
        // One Bangla letter makes the whole text Unicode.
        expect(smsParts(`${'a'.repeat(70)}ক`).parts).toBe(2);
    });

    it('counts a letter outside the basic plane once, and joins title and body like the server', () => {
        expect(smsParts('😀').chars).toBe(1);
        expect(smsText('Fee', 'Pay now')).toBe('Fee: Pay now');
        expect(smsText('  ', 'Pay now')).toBe('Pay now');
    });

    it('inserts a field at the cursor, over a selection, or at the end', () => {
        expect(insertField('Dear , hello', 'name', 5, 5)).toEqual({ text: 'Dear {name}, hello', cursor: 11 });
        expect(insertField('Dear XX', 'name', 5, 7)).toEqual({ text: 'Dear {name}', cursor: 11 });
        expect(insertField('Hi ', 'roll')).toEqual({ text: 'Hi {roll}', cursor: 9 });
        expect(insertField('', 'class', 99, 99).text).toBe('{class}');
    });

    it('builds the audience payload without empty parts', () => {
        expect(audiencePayload({})).toEqual({});
        expect(audiencePayload({ staff: null, people: [], education: null })).toEqual({});
        expect(audiencePayload({ staff: { role_ids: [] } })).toEqual({ staff: {} });
        expect(audiencePayload({ staff: { role_ids: ['r1'] }, people: ['u1'] })).toEqual({ staff: { role_ids: ['r1'] }, people: ['u1'] });
        expect(audiencePayload({ education: { session_id: 's1', level_ids: [], section_ids: ['x'], who: 'guardians' } })).toEqual({ education: { session_id: 's1', who: 'guardians', section_ids: ['x'] } });
        expect(audiencePayload({ education: { session_id: '', who: 'both' } })).toEqual({});
        expect(hasAudience({ staff: null })).toBe(false);
        expect(hasAudience({ staff: { role_ids: [] } })).toBe(true);
    });

    it('reads a saved audience back into the form', () => {
        expect(audienceForm(null)).toEqual({ staff: null, people: [], education: null });
        expect(audienceForm({ staff: {}, education: { session_id: 's', who: 'both' } })).toEqual({
            staff: { role_ids: [] }, people: [], education: { level_ids: [], section_ids: [], session_id: 's', who: 'both' },
        });
    });

    it('makes a 26-letter id that sorts by time', () => {
        const random = (n) => new Uint8Array(n).fill(7);
        const first = newUlid(1_700_000_000_000, random);
        expect(first).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);
        expect(newUlid(1_700_000_001_000, random) > first).toBe(true);
    });

    it('lets only a draft change and only a scheduled notice be cancelled', () => {
        expect(canEdit({ status: 'draft' })).toBe(true);
        expect(canEdit({ status: 'sent' })).toBe(false);
        expect(canCancel({ status: 'scheduled' })).toBe(true);
        expect(canCancel({ status: 'draft' })).toBe(false);
    });

    it('converts the schedule time both ways', () => {
        expect(toIso('')).toBe('');
        expect(toLocalInput(toIso('2026-11-20T09:30'))).toBe('2026-11-20T09:30');
        expect(toLocalInput(null)).toBe('');
    });

    it('has the same texts in Bangla and English', () => {
        expect(keys(bn).sort()).toEqual(keys(en).sort());
    });
});
