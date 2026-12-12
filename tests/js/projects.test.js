import { describe, expect, it } from 'vitest';
import { amountToMinor, columns, fileSize, groupMine, hoursText, initials, minutesFromText, orderAfterDrop, progress, projectTone, quantityToMilli, shiftDay, timeTone, weekDays } from '../../Modules/Projects/resources/js/lib';
import { moduleRoutes } from './support/moduleRoutes.js';
import en from '../../Modules/Projects/resources/js/locales/en/projects.json';
import bn from '../../Modules/Projects/resources/js/locales/bn/projects.json';

const keys = (object, prefix = '') => Object.entries(object).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`])).sort();

describe('projects screens', () => {
    it('registers its screens with the app shell, literal paths before the project', () => {
        const routes = moduleRoutes.filter((route) => route.meta.module === 'projects');
        expect(routes.map((route) => route.name)).toEqual(['projects', 'projects-mine', 'projects-timesheet', 'projects-cost-rates', 'projects-templates', 'project', 'projects-portal']);
        // Only the portal page opens for portal members.
        expect(routes.filter((route) => route.meta.portal).map((route) => route.path)).toEqual(['portal/projects/:id']);
        expect(routes.findIndex((route) => route.path === 'projects/my-tasks')).toBeLessThan(routes.findIndex((route) => route.path === 'projects/:id'));
        expect(routes.findIndex((route) => route.path === 'projects/timesheet')).toBeLessThan(routes.findIndex((route) => route.path === 'projects/:id'));
    });

    it('says everything in Bangla and English', () => {
        expect(keys(bn)).toEqual(keys(en));
    });

    it('works out progress and lays tasks out by status in their order', () => {
        expect(progress({ total: 3, done: 1 })).toBe(33);
        expect(progress({ total: 0, done: 0 })).toBe(0);
        const board = columns([{ id: 'b', status: 'todo', sort_order: 2 }, { id: 'a', status: 'todo', sort_order: 1 }, { id: 'c', status: 'done', sort_order: 3 }]);
        expect(board.todo.map((task) => task.id)).toEqual(['a', 'b']);
        expect(board.done.map((task) => task.id)).toEqual(['c']);
        expect(board.blocked).toEqual([]);
        expect(projectTone('active')).toBe('ok');
    });

    it('groups my tasks: overdue, this week, later, no due day', () => {
        const groups = groupMine([
            { id: 'late', due_on: '2026-10-20', status: 'doing' },
            { id: 'soon', due_on: '2026-11-03', status: 'todo' },
            { id: 'later', due_on: '2026-12-01', status: 'todo' },
            { id: 'free', due_on: null, status: 'todo' },
        ], '2026-10-29');
        expect(Object.fromEntries(Object.entries(groups).map(([key, tasks]) => [key, tasks.map((task) => task.id)])))
            .toEqual({ overdue: ['late'], week: ['soon'], later: ['later'], none: ['free'] });
    });

    it('orders the tasks after a card is dropped on the board', () => {
        const tasks = [
            { id: 'a', status: 'todo', sort_order: 1 }, { id: 'b', status: 'todo', sort_order: 2 },
            { id: 'c', status: 'doing', sort_order: 3 }, { id: 'd', status: 'done', sort_order: 4 },
        ];
        // Before another card, in another column.
        expect(orderAfterDrop(tasks, 'a', 'doing', 'c')).toEqual(['b', 'a', 'c', 'd']);
        // At the end of a column: after its last task.
        expect(orderAfterDrop(tasks, 'd', 'todo')).toEqual(['a', 'b', 'd', 'c']);
        // An empty column: at the very end.
        expect(orderAfterDrop(tasks, 'a', 'blocked')).toEqual(['b', 'c', 'd', 'a']);
        // Within a column: before the first.
        expect(orderAfterDrop(tasks, 'b', 'todo', 'a')).toEqual(['b', 'a', 'c', 'd']);
        expect(orderAfterDrop(tasks, 'x', 'todo')).toEqual(['a', 'b', 'c', 'd']);
    });

    it('reads typed money and quantities, Bangla digits too', () => {
        expect(amountToMinor('৪৫,০০০', 'BDT')).toBe(4500000);
        expect(amountToMinor('12.5', 'BDT')).toBe(1250);
        expect(amountToMinor('-1', 'BDT')).toBeNull();
        expect(amountToMinor('1.234', 'BDT')).toBeNull();
        expect(quantityToMilli('১.৫')).toBe(1500);
        expect(quantityToMilli('2')).toBe(2000);
        expect(quantityToMilli('0')).toBeNull();
        expect(quantityToMilli('1.2345')).toBeNull();
    });

    it('shows file sizes in KB or MB', () => {
        expect(fileSize(10)).toEqual({ unit: 'kb', size: 1 });
        expect(fileSize(350 * 1024)).toEqual({ unit: 'kb', size: 350 });
        expect(fileSize(1024 * 1024)).toEqual({ unit: 'mb', size: 1 });
        expect(fileSize(2.46 * 1024 * 1024)).toEqual({ unit: 'mb', size: 2.5 });
    });

    it('marks people with up to two letters', () => {
        expect(initials('Ayesha Siddika Rahman')).toBe('AR');
        expect(initials('karim')).toBe('KA');
        expect(initials('')).toBe('?');
    });

    it('reads typed time as minutes and shows it as h:mm (PJ-6)', () => {
        expect(minutesFromText('1:30')).toBe(90);
        expect(minutesFromText('১:৩০')).toBe(90);
        expect(minutesFromText('1.5')).toBe(90);
        expect(minutesFromText('1,25h')).toBe(75);
        expect(minutesFromText('90m')).toBe(90);
        expect(minutesFromText(' 2 ')).toBe(120);
        expect(minutesFromText('0')).toBeNull();
        expect(minutesFromText('25')).toBeNull();
        expect(minutesFromText('1:75')).toBeNull();
        expect(minutesFromText('abc')).toBeNull();
        expect(hoursText(90)).toBe('1:30');
        expect(hoursText(5)).toBe('0:05');
        expect(hoursText(0)).toBe('0:00');
    });

    it('lists a week from its first day and moves days across months (PJ-6)', () => {
        expect(weekDays('2026-11-28')).toEqual(['2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04']);
        expect(shiftDay('2026-12-01', -7)).toBe('2026-11-24');
        expect(timeTone('returned')).toBe('bad');
        expect(timeTone('approved')).toBe('ok');
    });
});

describe('projects gantt (PJ-8)', async () => {
    const { addDays, byDate, chartRange, daysBetween, draggedDays, reaches, span, weekday } = await import('../../Modules/Projects/resources/js/gantt');

    it('counts plain days in UTC', () => {
        expect(addDays('2026-12-30', 3)).toBe('2027-01-02');
        expect(addDays('2026-03-01', -1)).toBe('2026-02-28');
        expect(daysBetween('2026-11-01', '2026-11-08')).toBe(7);
        expect(weekday('2026-12-12')).toBe(6);
    });

    it('draws a bar from start to due, one day when only one is known', () => {
        expect(span({ starts_on: '2026-11-01', due_on: '2026-11-03' })).toEqual({ begin: '2026-11-01', end: '2026-11-03' });
        expect(span({ starts_on: null, due_on: '2026-11-03' })).toEqual({ begin: '2026-11-03', end: '2026-11-03' });
        expect(span({ starts_on: null, due_on: null })).toBeNull();
        const range = chartRange({ project: { starts_on: '2026-11-01', due_on: null }, today: '2026-10-28', tasks: [{ starts_on: null, due_on: '2026-11-20' }], milestones: [{ due_on: '2026-12-01' }] });
        expect(range).toEqual({ from: '2026-10-26', to: '2026-12-08' });
    });

    it('moves a dragged bar keeping its length, or changes its last day', () => {
        const task = { starts_on: '2026-11-01', due_on: '2026-11-03' };
        expect(draggedDays(task, 'move', 2)).toEqual({ starts_on: '2026-11-03', due_on: '2026-11-05' });
        expect(draggedDays(task, 'end', 4)).toEqual({ starts_on: '2026-11-01', due_on: '2026-11-07' });
        // The end never goes before the start.
        expect(draggedDays(task, 'end', -5)).toBeNull();
        // A one-day task (due only) stretched: it gets a start.
        expect(draggedDays({ starts_on: null, due_on: '2026-11-03' }, 'end', 2)).toEqual({ starts_on: '2026-11-03', due_on: '2026-11-05' });
        expect(draggedDays({ starts_on: null, due_on: '2026-11-03' }, 'move', -1)).toEqual({ starts_on: null, due_on: '2026-11-02' });
    });

    it('finds circles and orders tasks by date', () => {
        const links = [{ from_task_id: 'a', to_task_id: 'b' }, { from_task_id: 'b', to_task_id: 'c' }];
        expect(reaches(links, 'a', 'c')).toBe(true);
        expect(reaches(links, 'c', 'a')).toBe(false);
        const tasks = [
            { id: 'x', starts_on: null, due_on: null, sort_order: 1 },
            { id: 'y', starts_on: '2026-11-05', due_on: null, sort_order: 2 },
            { id: 'z', starts_on: null, due_on: '2026-11-02', sort_order: 3 },
        ];
        expect(byDate(tasks).map((task) => task.id)).toEqual(['z', 'y', 'x']);
    });
});
