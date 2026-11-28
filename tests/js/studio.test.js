import { describe, expect, it } from 'vitest';
import { moveKey, normalize, problemsAt, renameEntity, renameField, renameKey, renameState, renameStep, retype, tabOf } from '../../resources/js/lib/studio.js';

const blueprint = () => normalize({
    key: 'dues',
    entities: {
        member: {
            title: 'name',
            search: ['name'],
            columns: ['name', 'phone'],
            fields: { name: { type: 'text' }, phone: { type: 'text' } },
            blocks: {
                workflow: { states: { pending: {}, active: {} }, transitions: { activate: { from: ['pending'], to: 'active' } }, locked: ['active'] },
                portal: { details: ['name'], states: ['active'], children: { due: { details: ['amount'], via: 'member_id' } } },
                approval: { approve: 'activate' },
            },
        },
        due: { fields: { member_id: { type: 'belongs_to', entity: 'member' }, amount: { type: 'money' } }, blocks: [] },
    },
});

describe('studio blueprint editing', () => {
    it('renames and moves a key in its place', () => {
        expect(Object.keys(renameKey({ a: 1, b: 2, c: 3 }, 'b', 'x'))).toEqual(['a', 'x', 'c']);
        expect(Object.keys(moveKey({ a: 1, b: 2, c: 3 }, 'c', -1))).toEqual(['a', 'c', 'b']);
        expect(Object.keys(moveKey({ a: 1, b: 2 }, 'a', -1))).toEqual(['a', 'b']);
    });

    it('makes empty maps the server sent as [] objects again', () => {
        expect(blueprint().entities.due.blocks).toEqual({});
        expect(normalize({ entities: [] }).entities).toEqual({});
    });

    it('renames a field everywhere the blueprint names it', () => {
        const b = blueprint();
        expect(renameField(b, 'member', 'name', 'full_name')).toBe(true);
        const member = b.entities.member;
        expect(Object.keys(member.fields)).toEqual(['full_name', 'phone']);
        expect(member.title).toBe('full_name');
        expect(member.search).toEqual(['full_name']);
        expect(member.blocks.portal.details).toEqual(['full_name']);
        expect(renameField(b, 'due', 'amount', 'sum')).toBe(true);
        expect(member.blocks.portal.children.due.details).toEqual(['sum']);
        // Taken or badly spelt names are refused.
        expect(renameField(b, 'member', 'phone', 'full_name')).toBe(false);
        expect(renameField(b, 'member', 'phone', 'Phone')).toBe(false);
    });

    it('renames an entity with its links and portal children', () => {
        const b = blueprint();
        expect(renameEntity(b, 'due', 'fee')).toBe(true);
        expect(Object.keys(b.entities)).toEqual(['member', 'fee']);
        expect(Object.keys(b.entities.member.blocks.portal.children)).toEqual(['fee']);
        renameEntity(b, 'member', 'person');
        expect(b.entities.fee.fields.member_id.entity).toBe('person');
    });

    it('renames states and steps where the workflow and blocks name them', () => {
        const b = blueprint();
        const member = b.entities.member;
        expect(renameState(member, 'active', 'live')).toBe(true);
        expect(member.blocks.workflow.transitions.activate.to).toBe('live');
        expect(member.blocks.workflow.locked).toEqual(['live']);
        expect(member.blocks.portal.states).toEqual(['live']);
        expect(renameStep(member, 'activate', 'files')).toBe(false);
        expect(renameStep(member, 'activate', 'start')).toBe(true);
        expect(member.blocks.approval.approve).toBe('start');
    });

    it('changes a field type keeping its label and dropping what the old type needed', () => {
        expect(retype({ type: 'enum', required: true, label: { en: 'Kind', bn: 'ধরন' }, options: { a: {} } }, 'date', [])).toEqual({ type: 'date', required: true, label: { en: 'Kind', bn: 'ধরন' } });
        expect(retype({ type: 'text', label: {} }, 'belongs_to', ['member']).entity).toBe('member');
    });

    it('sends each problem to its tab, and finds the problems inside a place', () => {
        expect(tabOf('entities.member.fields.name.type')).toBe('entities');
        expect(tabOf('entities.member.search.name')).toBe('list');
        expect(tabOf('entities.member.blocks.workflow.states')).toBe('workflow');
        expect(tabOf('entities.member.blocks.portal.details')).toBe('blocks');
        expect(tabOf('rules.0.name')).toBe('rules');
        expect(tabOf('requires.0')).toBe('info');
        expect(tabOf(null)).toBe(null);
        const problems = [{ path: 'entities.member.fields.name.type' }, { path: 'entities.member.fields.names' }];
        expect(problemsAt(problems, 'entities.member.fields.name')).toHaveLength(1);
    });
});
