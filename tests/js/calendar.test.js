import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { banglaDate, banglaDateText, byDay, gridSpan, hijriDateText, itemTone, itemsOn, monthGrid, weekOrder } from '../../Modules/Calendar/resources/js/lib.js';
import { moduleRoutes } from './support/moduleRoutes.js';
import en from '../../Modules/Calendar/resources/js/locales/en/calendar.json';
import bn from '../../Modules/Calendar/resources/js/locales/bn/calendar.json';

function keys(tree, prefix = '') {
    return Object.entries(tree).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]));
}

describe('calendar screens', () => {
    it('registers the month, holidays and portal pages behind the module', () => {
        const routes = moduleRoutes.filter((route) => route.meta.module === 'calendar');
        expect(routes.map((route) => route.path)).toEqual(['calendar', 'calendar/holidays', 'portal/calendar/:record?']);
        expect(routes.filter((route) => route.meta.portal).map((route) => route.name)).toEqual(['calendar-portal']);
        expect(routes.every((route) => route.meta.ns.includes('calendar'))).toBe(true);
    });

    it('speaks Bangla and English with the same keys, and has every key the screens use', () => {
        expect(keys(bn).sort()).toEqual(keys(en).sort());
        const known = new Set(keys(en));
        const dir = join(__dirname, '../../Modules/Calendar/resources/js');
        const files = ['pages', 'components'].flatMap((sub) => readdirSync(join(dir, sub)).map((name) => join(dir, sub, name)));
        const used = files.flatMap((file) => [...readFileSync(file, 'utf8').matchAll(/(?<!(?:page|module): )'calendar\.([a-z_.0-9]+)'/g)].map((match) => match[1]));
        expect(used.filter((key) => !known.has(key))).toEqual([]);
        for (const kind of ['event', 'meeting', 'academic', 'sports', 'cultural', 'religious', 'other']) expect(en.kinds[kind]).toBeTruthy();
    });

    it('gives the Bangla date by Bangladesh\'s revised calendar', () => {
        expect(banglaDate('2026-04-14')).toEqual({ day: 1, month: 0, year: 1433 });
        expect(banglaDate('2026-04-13')).toEqual({ day: 30, month: 11, year: 1432 });
        expect(banglaDate('2026-12-16')).toEqual({ day: 1, month: 8, year: 1433 }); // Victory Day: 1 Poush
        expect(banglaDate('2026-02-21')).toEqual({ day: 8, month: 10, year: 1432 }); // 8 Falgun
        expect(banglaDate('2026-03-26')).toEqual({ day: 12, month: 11, year: 1432 }); // 12 Choitro
        // Falgun has 29 days, 30 when that February has a 29th: Choitro starts on 15 March either way.
        expect(banglaDate('2027-03-14')).toEqual({ day: 29, month: 10, year: 1433 });
        expect(banglaDate('2027-03-15')).toEqual({ day: 1, month: 11, year: 1433 });
        expect(banglaDate('2028-03-14')).toEqual({ day: 30, month: 10, year: 1434 });
        expect(banglaDate('2028-03-15')).toEqual({ day: 1, month: 11, year: 1434 });
        expect(banglaDateText('2026-12-16', 'bn')).toBe('১ পৌষ ১৪৩৩');
        expect(banglaDateText('2026-12-16', 'en', false)).toBe('1 Poush');
        expect(typeof hijriDateText('2026-03-20', 'en')).toBe('string');
    });

    it('lays out a month in whole weeks from the week\'s first day', () => {
        const weeks = monthGrid('2026-03-10', 'sat');
        expect(weeks.every((week) => week.length === 7)).toBe(true);
        expect(weeks[0][0].iso).toBe('2026-02-28'); // a Saturday
        expect(weeks[0].find((day) => day.inMonth).iso).toBe('2026-03-01');
        expect(weeks.at(-1).at(-1).iso).toBe('2026-04-03');
        expect(gridSpan('2026-03-10', 'mon')).toEqual({ from: '2026-02-23', to: '2026-04-05' });
        expect(weekOrder('sat')).toEqual([6, 0, 1, 2, 3, 4, 5]);
    });

    it('finds the items of a day, groups a list by day and colours each kind', () => {
        const items = [
            { source: 'school_holiday', id: 'h', starts_on: '2026-03-17', ends_on: '2026-03-18' },
            { source: 'event', id: 'e', kind: 'sports', starts_on: '2026-03-18', ends_on: '2026-03-18' },
            { source: 'exam', id: 'x', starts_on: '2026-02-27', ends_on: '2026-02-27' },
        ];
        expect(itemsOn(items, '2026-03-18').map((item) => item.id)).toEqual(['h', 'e']);
        expect(byDay(items, '2026-03-01', '2026-03-31').map((group) => group.day)).toEqual(['2026-03-17', '2026-03-18']);
        expect(items.map(itemTone)).toEqual(['bad', 'ok', 'brand']);
    });
});
