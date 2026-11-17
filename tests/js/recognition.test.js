import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { addPerson, fieldErrors, recipientsBody, statusTone, yearRange } from '../../Modules/Recognition/resources/js/lib.js';
import { matchReports, rememberReport } from '../../resources/js/lib/reports.js';
import { attendedPercent } from '../../Modules/StudentAttendance/resources/js/lib.js';
import { moduleRoutes } from './support/moduleRoutes.js';
import en from '../../Modules/Recognition/resources/js/locales/en/recognition.json';
import bn from '../../Modules/Recognition/resources/js/locales/bn/recognition.json';
import reportsEn from '../../resources/js/locales/en/reports.json';
import reportsBn from '../../resources/js/locales/bn/reports.json';

function keys(tree, prefix = '') {
    return Object.entries(tree).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]));
}

describe('award screens (EDU-16)', () => {
    it('registers the awards, kinds and portal pages behind the module', () => {
        const routes = moduleRoutes.filter((route) => route.meta.module === 'recognition');
        expect(routes.map((route) => route.path)).toEqual(['recognition', 'recognition/types', 'portal/awards/:record?']);
        expect(routes.filter((route) => route.meta.portal).map((route) => route.name)).toEqual(['recognition-portal']);
        expect(routes.every((route) => route.meta.ns.includes('recognition'))).toBe(true);
    });

    it('speaks Bangla and English with the same keys, and has every key the screens use', () => {
        expect(keys(bn).sort()).toEqual(keys(en).sort());
        const known = new Set(keys(en));
        const dir = join(__dirname, '../../Modules/Recognition/resources/js');
        const files = ['pages', 'components'].flatMap((sub) => readdirSync(join(dir, sub)).map((name) => join(dir, sub, name)));
        const used = files.flatMap((file) => [...readFileSync(file, 'utf8').matchAll(/(?<!(?:page|module): )'recognition\.([a-z_.0-9]+)'/g)].map((match) => match[1]));
        expect(used.filter((key) => !known.has(key))).toEqual([]);
        // Keys built from data: states, kinds of person, decisions, consent sources.
        for (const status of ['approved', 'pending', 'rejected', 'cancelled']) expect(en.status[status]).toBeTruthy();
        for (const type of ['student', 'employee', 'other']) {
            expect(bn.recipient[type]).toBeTruthy();
            expect(en.report[`to_${type}`]).toBeTruthy();
        }
        for (const action of ['approve', 'reject', 'cancel']) {
            expect(en.decide[`${action}_title`]).toBeTruthy();
            expect(en.decide[`done_${action}`]).toBeTruthy();
        }
        for (const source of ['portal', 'staff']) {
            expect(en.awards[`consent_${source}`]).toBeTruthy();
            expect(en.web[`has_consent_${source}`]).toBeTruthy();
        }
        for (const page of ['awards', 'types', 'portal']) expect(bn.guide[page].steps['1']).toBeTruthy();
    });

    it('keeps each person once in a team, and sends ids for known people and names for the rest', () => {
        let team = addPerson([], { type: 'student', id: 'S1', name: 'Rahim', code: 'ST-1' });
        team = addPerson(team, { type: 'student', id: 'S1', name: 'Rahim' });
        team = addPerson(team, { type: 'other', name: '  Guest Speaker ' });
        team = addPerson(team, { type: 'other', name: 'guest speaker' });
        team = addPerson(team, { type: 'other', name: '   ' });
        expect(team.map((person) => person.name)).toEqual(['Rahim', 'Guest Speaker']);
        expect(recipientsBody(team)).toEqual([{ type: 'student', id: 'S1' }, { type: 'other', name: 'Guest Speaker' }]);
    });

    it('colours states, names the field a refusal points at, and offers this year for the report', () => {
        expect(statusTone('pending')).toBe('warn');
        expect(statusTone('approved')).toBe('ok');
        expect(fieldErrors({ data: { field: 'consent_note' }, message: 'Write how they agreed' })).toEqual({ consent_note: ['Write how they agreed'] });
        expect(fieldErrors({ message: 'x' })).toBeNull();
        expect(yearRange('2026-10-28')).toEqual({ from: '2026-01-01', to: '2026-12-31' });
        expect(yearRange('')).toEqual({ from: '', to: '' });
    });
});

describe('the reports page (EDU-16)', () => {
    const modules = [
        { module: 'accounting', name: 'Accounting', reports: [{ key: 'day_book', label: 'Day book', description: 'Cash and bank' }] },
        { module: 'student_attendance', name: 'Student attendance', reports: [{ key: 'register', label: 'Monthly register' }, { key: 'yearly', label: 'Yearly attendance' }] },
    ];

    it('finds reports by module name, report name or line, in any case', () => {
        expect(matchReports(modules, '')).toBe(modules);
        expect(matchReports(modules, 'YEARLY')).toEqual([{ ...modules[1], reports: [modules[1].reports[1]] }]);
        expect(matchReports(modules, 'bank').map((module) => module.module)).toEqual(['accounting']);
        expect(matchReports(modules, 'attendance')[0].reports).toHaveLength(2);
        expect(matchReports(modules, 'payroll')).toEqual([]);
    });

    it('remembers the last four reports opened, newest first, each once', () => {
        let recent = [];
        for (const key of ['a', 'b', 'c', 'a', 'd', 'e']) recent = rememberReport(recent, key);
        expect(recent).toEqual(['e', 'd', 'a', 'c']);
    });

    it('has its words and guide in Bangla and English', () => {
        expect(keys(reportsBn).sort()).toEqual(keys(reportsEn).sort());
        expect(reportsBn.guide.hub.steps['1']).toBeTruthy();
    });

    it('gives a student\'s year as a whole percent of school days', () => {
        expect(attendedPercent({ present: 17, days: 20 })).toBe(85);
        expect(attendedPercent({ present: 0, days: 0 })).toBeNull();
    });
});
