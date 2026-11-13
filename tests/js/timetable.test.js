import { describe, expect, it } from 'vitest';
import {
    canDropOn, cellKey, clashMessages, defaultEnd, hm, nextPeriod, openingDay, orderedDays, pickRemembered, rangeText, rowsFromPeriods, rowsFromSlots, slotsIn, statusTone, timeText,
} from '../../Modules/Timetable/resources/js/lib';
import en from '../../Modules/Timetable/resources/js/locales/en/timetable.json';
import bn from '../../Modules/Timetable/resources/js/locales/bn/timetable.json';

const WEEK = ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'];

function keys(object, prefix = '') {
    return Object.entries(object).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]));
}

describe('class routine', () => {
    it('writes times people read, in the screen digits', () => {
        expect(hm('08:00:00')).toBe('08:00');
        expect(timeText('08:05')).toBe('08:05');
        expect(timeText('13:45:00', (value) => `#${value}`)).toBe('#13:#45');
        expect(timeText('09:05', (value) => `#${value}`)).toBe('#0#9:#0#5');
        expect(rangeText('08:00', '08:45')).toBe('08:00–08:45');
        expect(timeText(null)).toBe('');
    });

    it('ends a period without an end after the default length', () => {
        expect(defaultEnd('10:00', 45)).toBe('10:45');
        expect(defaultEnd('23:30', 45)).toBe('');
        expect(defaultEnd('', 45)).toBe('');
    });

    it('starts the next period where the last one ended', () => {
        expect(nextPeriod([], 45)).toMatchObject({ number: 1, starts_at: '08:00' });
        expect(nextPeriod([{ number: 2, starts_at: '08:45', ends_at: '09:30' }], 45)).toMatchObject({ number: 3, starts_at: '09:30' });
        expect(nextPeriod([{ number: 1, starts_at: '08:00', ends_at: '' }], 45)).toMatchObject({ number: 2, starts_at: '08:45' });
    });

    it('keeps the working days in week order', () => {
        expect(orderedDays(['fri', 'sun', 'mon'], WEEK)).toEqual(['sun', 'mon', 'fri']);
        expect(openingDay(['sun', 'mon'], 'mon')).toBe('mon');
        expect(openingDay(['sun', 'mon'], 'fri')).toBe('sun');
        expect(openingDay([], 'fri')).toBe('');
    });

    it('builds grid rows from periods (breaks kept) and from classes', () => {
        const rows = rowsFromPeriods([
            { id: 'b', number: 2, name: { en: 'Tiffin' }, starts_at: '09:30', ends_at: '10:00', is_break: true },
            { id: 'a', number: 1, name: { en: '1st' }, starts_at: '08:00:00', ends_at: '09:30:00', is_break: false },
        ]);
        expect(rows.map((row) => [row.key, row.is_break])).toEqual([['a', false], ['b', true]]);
        const slots = [
            { id: '1', day: 'sun', starts_at: '10:00:00', ends_at: '10:45:00' },
            { id: '2', day: 'mon', starts_at: '08:00:00', ends_at: '08:45:00' },
            { id: '3', day: 'tue', starts_at: '08:00', ends_at: '08:45' },
        ];
        const byTime = rowsFromSlots(slots);
        expect(byTime.map((row) => row.starts_at)).toEqual(['08:00', '10:00']);
        expect(slotsIn(slots, 'tue', byTime[0], (slot) => `${hm(slot.starts_at)}-${hm(slot.ends_at)}`).map((slot) => slot.id)).toEqual(['3']);
    });

    it('lets a class be dropped only on another class period', () => {
        const slot = { day: 'sun', period_id: 'p1' };
        expect(canDropOn(slot, 'sun', { key: 'p1', is_break: false })).toBe(false);
        expect(canDropOn(slot, 'mon', { key: 'p1', is_break: false })).toBe(true);
        expect(canDropOn(slot, 'mon', { key: 'p2', is_break: true })).toBe(false);
        expect(cellKey('sun', 'p1')).toBe('sun|p1');
    });

    it('shows each clash message once, from a failed save or a check', () => {
        expect(clashMessages({ data: { clashes: [{ message: 'A' }, { message: 'A' }, { message: 'B' }] } })).toEqual(['A', 'B']);
        expect(clashMessages({ clashes: [{ message: 'C' }] })).toEqual(['C']);
        expect(clashMessages(null)).toEqual([]);
    });

    it('remembers only a section that still exists, and gives each status a tone', () => {
        expect(pickRemembered([{ id: 'a' }], 'a')).toBe('a');
        expect(pickRemembered([{ id: 'a' }], 'gone')).toBe('');
        expect(['draft', 'published', 'x'].map(statusTone)).toEqual(['warn', 'ok', 'neutral']);
    });

    it('has every Bangla text the English has', () => {
        expect(keys(bn).sort()).toEqual(keys(en).sort());
    });
});
