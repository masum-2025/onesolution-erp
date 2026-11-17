import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { STATE_TONES, latinDate, progressTone, splitTitles, topicState } from '../../Modules/LessonPlans/resources/js/lib.js';
import { moduleRoutes } from './support/moduleRoutes.js';
import en from '../../Modules/LessonPlans/resources/js/locales/en/lesson_plans.json';
import bn from '../../Modules/LessonPlans/resources/js/locales/bn/lesson_plans.json';

function keys(tree, prefix = '') {
    return Object.entries(tree).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]));
}

describe('lesson plan screens', () => {
    it('registers staff screens and the portal page behind the module', () => {
        const routes = moduleRoutes.filter((route) => route.meta.module === 'lesson_plans');
        expect(routes.map((route) => route.name)).toEqual(['lesson-plans-plan', 'lesson-plans-syllabus', 'lesson-plans-progress', 'lesson-plans-portal']);
        // The manifest's menu and portal page addresses.
        expect(routes.map((route) => route.path)).toEqual(['lesson-plans', 'lesson-plans/syllabus', 'lesson-plans/progress', 'portal/lesson-plans/:record?']);
        expect(routes.filter((route) => route.meta.portal).map((route) => route.name)).toEqual(['lesson-plans-portal']);
        expect(routes.every((route) => route.meta.ns.includes('lesson_plans'))).toBe(true);
    });

    it('speaks Bangla and English with the same keys, and has every key the screens use', () => {
        expect(keys(bn).sort()).toEqual(keys(en).sort());
        const known = new Set(keys(en));
        const dir = join(__dirname, '../../Modules/LessonPlans/resources/js');
        const files = ['pages', 'components'].flatMap((sub) => readdirSync(join(dir, sub)).map((name) => join(dir, sub, name)));
        const used = files.flatMap((file) => [...readFileSync(file, 'utf8').matchAll(/(?<!(?:page|module): )'lesson_plans\.([a-z_.0-9]+)'/g)].map((match) => match[1]));
        expect(used.filter((key) => !known.has(key))).toEqual([]);
        // Every state a topic can be in has a word and a tone.
        for (const state of ['done', 'behind', 'due', 'planned', 'none']) {
            expect(en.states[state]).toBeTruthy();
            expect(STATE_TONES[state]).toBeTruthy();
        }
        expect(en.states.waiting).toBeTruthy();
    });

    it('takes many titles pasted one per line, without list numbers or bullets', () => {
        expect(splitTitles('1. Numbers\n2) Fractions\n\n  - Geometry  \n• Area')).toEqual(['Numbers', 'Fractions', 'Geometry', 'Area']);
        expect(splitTitles('১. সংখ্যা\n২. ভগ্নাংশ')).toEqual(['সংখ্যা', 'ভগ্নাংশ']);
        expect(splitTitles('a) Place  value')).toEqual(['Place value']);
        expect(splitTitles('2026 budget')).toEqual(['2026 budget']);
        expect(splitTitles(Array.from({ length: 60 }, (_, i) => `T${i}`).join('\n'))).toHaveLength(50);
        expect(splitTitles('')).toEqual([]);
    });

    it('says where a topic stands and how a subject is doing', () => {
        const today = '2026-03-10';
        expect(topicState(null, today)).toBe('none');
        expect(topicState({ done_on: '2026-03-09', behind: false }, today)).toBe('done');
        expect(topicState({ planned_start: '2026-03-01', planned_end: '2026-03-02', behind: true }, today)).toBe('behind');
        expect(topicState({ planned_start: '2026-03-09', planned_end: '2026-03-10', behind: false }, today)).toBe('due');
        expect(topicState({ planned_start: '2026-03-20', planned_end: '2026-03-22', behind: false }, today)).toBe('planned');
        expect(progressTone({ topics: 0 })).toBe('neutral');
        expect(progressTone({ topics: 5, done: 1, due: 3, behind: 1 })).toBe('bad');
        expect(progressTone({ topics: 5, done: 1, due: 3, behind: 0 })).toBe('warn');
        expect(progressTone({ topics: 5, done: 3, due: 3, behind: 0 })).toBe('ok');
        expect(latinDate('২০২৬-০৩-০৯')).toBe('2026-03-09');
    });
});
