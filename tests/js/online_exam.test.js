import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { attemptTone, centiInput, clockText, marksText, stateTone, testTone, toCenti } from '../../Modules/OnlineExam/resources/js/lib.js';
import { moduleRoutes } from './support/moduleRoutes.js';
import en from '../../Modules/OnlineExam/resources/js/locales/en/online_exam.json';
import bn from '../../Modules/OnlineExam/resources/js/locales/bn/online_exam.json';

function keys(tree, prefix = '') {
    return Object.entries(tree).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]));
}

describe('online exam screens', () => {
    it('registers staff screens and portal screens behind the module, fixed paths before an id', () => {
        const routes = moduleRoutes.filter((route) => route.meta.module === 'online_exam');
        expect(routes.map((route) => route.name)).toEqual(['online-tests', 'online-questions', 'online-instructions', 'online-results', 'online-tests-portal', 'online-test-take', 'online-test-result']);
        expect(routes.filter((route) => route.meta.portal).map((route) => route.name)).toEqual(['online-tests-portal', 'online-test-take', 'online-test-result']);
        // The manifest's portal page (/portal/online-exams/{record}) opens the list.
        expect(routes.find((route) => route.name === 'online-tests-portal').path).toBe('portal/online-exams/:record?');
        expect(routes.every((route) => route.meta.ns.includes('online_exam'))).toBe(true);
    });

    it('speaks Bangla and English with the same keys, and has every key the screens use', () => {
        expect(keys(bn).sort()).toEqual(keys(en).sort());
        const known = new Set(keys(en));
        const dir = join(__dirname, '../../Modules/OnlineExam/resources/js');
        const files = ['pages', 'components'].flatMap((sub) => readdirSync(join(dir, sub)).map((name) => join(dir, sub, name)));
        const used = files.flatMap((file) => [...readFileSync(file, 'utf8').matchAll(/(?<!page: )'online_exam\.([a-z_.0-9]+)'/g)].map((match) => match[1]));
        expect(used.filter((key) => !known.has(key))).toEqual([]);
    });

    it('reads typed marks in English or Bangla digits as hundredths, never floats', () => {
        expect(toCenti('2.5')).toBe(250);
        expect(toCenti('২.৫')).toBe(250);
        expect(toCenti('1')).toBe(100);
        expect(toCenti('0.05')).toBe(5);
        expect(toCenti('1.234')).toBeNull();
        expect(toCenti('-1')).toBeNull();
        expect(toCenti('')).toBeNull();
        expect(centiInput(250)).toBe('2.5');
        expect(centiInput(null)).toBe('');
        expect(marksText(null)).toBe('—');
    });

    it('shows the time left as a clock and never below zero', () => {
        expect(clockText(0)).toMatch(/0+:0+/);
        expect(clockText(-5)).toBe(clockText(0));
        expect(clockText(3725).split(':')).toHaveLength(3);
        expect(clockText(125).split(':')).toHaveLength(2);
    });

    it('gives each status a tone', () => {
        expect(testTone('published')).toBe('ok');
        expect(attemptTone('marking')).toBe('warn');
        expect(stateTone('open')).toBe('ok');
        expect(stateTone('nonsense')).toBe('neutral');
    });
});
