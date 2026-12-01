import { describe, expect, it } from 'vitest';
import { aiNotesOf, automationsOf, blankAction, blankValue, forgetAiNotes, mapColumns, moveKey, normalize, previewOf, problemsAt, renameEntity, renameField, renameKey, renameState, renameStep, rememberAiNotes, retype, sampleRows, tabOf } from '../../resources/js/lib/studio.js';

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
        expect(tabOf('entities.member.automations.0.do.1.value')).toBe('automations');
        expect(tabOf('requires.0')).toBe('info');
        expect(tabOf(null)).toBe(null);
        const problems = [{ path: 'entities.member.fields.name.type' }, { path: 'entities.member.fields.names' }];
        expect(problemsAt(problems, 'entities.member.fields.name')).toHaveLength(1);
    });
});

describe('studio preview (VB-3c)', () => {
    const dues = () => normalize({
        key: 'dues',
        entities: {
            member: { label: { en: 'Member', bn: 'সদস্য' }, fields: { name: { type: 'text', label: { en: 'Name', bn: 'নাম' } }, kind: { type: 'enum', options: { a: {}, b: {} } } } },
            due: {
                title: 'period',
                columns: ['period', 'amount', 'gone'],
                fields: {
                    member_id: { type: 'belongs_to', entity: 'member' },
                    period: { type: 'text', label: { en: 'Period', bn: 'সময়কাল' } },
                    amount: { type: 'money' },
                    due_on: { type: 'date' },
                    paid: { type: 'boolean' },
                },
                blocks: { numbering: { prefix: 'DUE' }, workflow: { states: { draft: {}, done: {} }, transitions: { finish: { from: ['draft'], to: 'done' } }, locked: ['done'] } },
            },
        },
    });

    it('reads the list the way the generator does', () => {
        const member = previewOf(dues(), 'member');
        expect(member.title).toBe('name');
        expect(member.columns).toEqual(['name', 'kind']);
        const due = previewOf(dues(), 'due');
        expect(due.title).toBe('period');
        expect(due.columns).toEqual(['period', 'amount']);
        expect(due.numbered).toBe(true);
        expect(due.states.map((state) => state.key)).toEqual(['draft', 'done']);
        expect(previewOf(dues(), 'nothing')).toBeNull();
    });

    it('makes the same sample records every time, money in minor units', () => {
        const rows = sampleRows(dues(), 'due', 'en', 3);
        expect(rows).toEqual(sampleRows(dues(), 'due', 'en', 3));
        expect(rows[0]).toMatchObject({ number: 'DUE-00001', period: 'Period 1', member_id: 'Member 1', amount: 125000, due_on: '2026-01-05', paid: true, status: 'draft' });
        expect(rows[1]).toMatchObject({ amount: 250000, due_on: '2026-01-12', paid: false, status: 'done' });
        expect(Number.isInteger(rows[2].amount)).toBe(true);
        expect(sampleRows(dues(), 'member', 'bn', 2).map((row) => row.kind)).toEqual(['a', 'b']);
        expect(sampleRows(dues(), 'member', 'bn', 1, () => '১')[0].name).toBe('নাম ১');
    });

    it('lays the module map out as needs, this, needed by', () => {
        const columns = mapColumns({
            nodes: [
                { key: 'dues', is_this: true, events: [] },
                { key: 'accounting', events: ['X'] },
                { key: 'core', events: [] },
                { key: 'reports', events: [] },
            ],
            edges: [{ from: 'dues', to: 'accounting' }, { from: 'accounting', to: 'core' }, { from: 'reports', to: 'dues' }],
        });
        expect(columns.self.key).toBe('dues');
        expect(columns.self.needs).toEqual(['accounting']);
        expect(columns.needs.map((node) => node.key)).toEqual(['accounting', 'core']);
        expect(columns.needs[0].needs).toEqual(['core']);
        expect(columns.usedBy.map((node) => node.key)).toEqual(['reports']);
        expect(mapColumns(null)).toEqual({ needs: [], self: null, usedBy: [] });
    });
});

describe('AI draft notes (VB-4)', () => {
    it('keeps only strings, reads them back once stored, and forgets them on close', () => {
        expect(aiNotesOf('01ABC')).toBeNull();
        rememberAiNotes('01ABC', { assumptions: ['Dues in taka', '', 5], questions: 'not a list' });
        expect(aiNotesOf('01ABC')).toEqual({ assumptions: ['Dues in taka'], questions: [] });
        forgetAiNotes('01ABC');
        expect(aiNotesOf('01ABC')).toBeNull();
        sessionStorage.setItem('os.studio-ai.broken', '{oops');
        expect(aiNotesOf('broken')).toBeNull();
    });
});

describe('studio automations (VB-5d-3b)', () => {
    const shop = () => normalize({
        key: 'shop',
        entities: {
            order: {
                fields: { title: { type: 'text', unique: true }, amount: { type: 'money' }, kind: { type: 'enum', options: { a: {}, b: {} } } },
                blocks: { workflow: { states: { draft: {}, done: {} }, transitions: { finish: { from: ['draft'], to: 'done' } } } },
                automations: [
                    { when: { on: 'step', step: 'finish' }, do: [{ action: 'set_field', field: 'kind', value: 'a' }] },
                    { when: { on: 'state', state: 'done' }, do: [{ action: 'create_record', entity: 'task', link: 'order_id', fields: [] }] },
                ],
            },
            task: { fields: { name: { type: 'text', required: true }, order_id: { type: 'belongs_to', entity: 'order' } } },
        },
    });

    it('starts actions with sensible choices', () => {
        const b = shop();
        expect(blankAction('set_field', 'order', b)).toEqual({ action: 'set_field', field: 'amount', value: 0 }); // not the unique title
        expect(blankAction('create_record', 'order', b)).toEqual({ action: 'create_record', entity: 'task', link: 'order_id', fields: {} });
        expect(blankAction('notify', 'order', b).message).toEqual({ en: '', bn: '' });
        expect(blankValue({ type: 'date' })).toBe('today');
        expect(blankValue({ type: 'enum', options: { x: {} } })).toBe('x');
        expect(b.entities.order.automations[1].do[0].fields).toEqual({});
    });

    it('follows renamed steps, states, fields and entities', () => {
        const b = shop();
        const order = b.entities.order;
        order.automations[1].do[0].fields = { name: { from: 'title' } };
        renameStep(order, 'finish', 'close');
        renameState(order, 'done', 'closed');
        renameField(b, 'order', 'kind', 'sort');
        renameField(b, 'order', 'title', 'heading');
        renameField(b, 'task', 'order_id', 'parent_id');
        renameField(b, 'task', 'name', 'label');
        renameEntity(b, 'task', 'job');
        expect(automationsOf(order)[0]).toEqual({ when: { on: 'step', step: 'close' }, do: [{ action: 'set_field', field: 'sort', value: 'a' }] });
        expect(automationsOf(order)[1].when.state).toBe('closed');
        expect(automationsOf(order)[1].do[0]).toEqual({ action: 'create_record', entity: 'job', link: 'parent_id', fields: { label: { from: 'heading' } } });
    });
});
