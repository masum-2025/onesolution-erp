import { describe, expect, it } from 'vitest';
import { addDays, daysBetween, isoWeekday, loadTone, standardMinutes, statusTone } from '../../Modules/ProductionPlanning/resources/js/lib';

describe('production planning', () => {
    it('walks days across months and years', () => {
        expect(addDays('2026-11-30', 1)).toBe('2026-12-01');
        expect(addDays('2026-12-31', 1)).toBe('2027-01-01');
        expect(addDays('2026-11-23', -7)).toBe('2026-11-16');
        expect(daysBetween('2026-11-28', '2026-12-02')).toEqual(['2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02']);
        expect(daysBetween('2026-12-02', '2026-11-28')).toEqual([]);
    });

    it('knows the ISO day of the week (Friday = 5, Sunday = 7)', () => {
        expect(isoWeekday('2026-11-23')).toBe(1);
        expect(isoWeekday('2026-11-27')).toBe(5);
        expect(isoWeekday('2026-11-29')).toBe(7);
    });

    it('names a day\'s load and the tones, never by colour alone', () => {
        expect(loadTone(null)).toBe('none');
        expect(loadTone(0)).toBe('free');
        expect(loadTone(4000)).toBe('busy');
        expect(loadTone(9500)).toBe('full');
        expect(loadTone(10400)).toBe('over');
        expect(statusTone('late')).toBe('bad');
        expect(statusTone('firm')).toBe('brand');
        expect(statusTone('closed')).toBe('bad');
        expect(standardMinutes(5760000)).toBe(5760);
    });
});
