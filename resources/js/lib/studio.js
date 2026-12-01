/**
 * The module Studio's editor helpers (VB-3b). A blueprint's objects keep
 * their order (the first field is the title, the first state is where a
 * record starts), so a key is renamed or moved by building the object again
 * in the new order, never by adding at the end.
 */
import { forgetTabNote, readTabNote, writeTabNote } from './storage.js';

/** snake_case names the generator accepts (fields, states, steps, entities). */
export const NAME = /^[a-z][a-z0-9_]{0,29}$/;

export const blankLabel = () => ({ en: '', bn: '' });

/** The same object with one key renamed, in the same place. */
export function renameKey(object, from, to) {
    if (from === to || !to || Object.hasOwn(object, to)) return object;
    return Object.fromEntries(Object.entries(object).map(([key, value]) => [key === from ? to : key, value]));
}

/** The same object with one key moved up (-1) or down (+1). */
export function moveKey(object, key, step) {
    const entries = Object.entries(object);
    const at = entries.findIndex(([name]) => name === key);
    const to = at + step;
    if (at < 0 || to < 0 || to >= entries.length) return object;
    [entries[at], entries[to]] = [entries[to], entries[at]];
    return Object.fromEntries(entries);
}

export function withoutKey(object, key) {
    return Object.fromEntries(Object.entries(object).filter(([name]) => name !== key));
}

/** A free name: base, base_2, base_3 … */
export function freeName(object, base) {
    let name = base;
    for (let i = 2; Object.hasOwn(object, name); i++) name = `${base}_${i}`;
    return name;
}

/** A label shown in the reader's language, the other one if empty. */
export function labelOf(label, locale) {
    if (!label || typeof label !== 'object') return '';
    return label[locale] || label.en || label.bn || '';
}

/**
 * Which tab of the editor a problem's place belongs to: info, entities,
 * list, workflow, blocks, rules, or null (the code, or no place).
 */
export function tabOf(path) {
    if (!path) return null;
    if (path.startsWith('rules')) return 'rules';
    const entity = path.match(/^entities\.[^.]+\.(\w+)(?:\.(\w+))?/);
    if (entity) {
        if (entity[1] === 'automations') return 'automations';
        if (entity[1] === 'blocks') return entity[2] === 'workflow' ? 'workflow' : 'blocks';
        if (['title', 'search', 'filters', 'columns'].includes(entity[1])) return 'list';
        return 'entities';
    }
    if (path.startsWith('entities')) return 'entities';
    if (['key', 'name', 'description', 'icon', 'requires', 'sectors', 'plans'].some((key) => path === key || path.startsWith(`${key}.`))) return 'info';
    return null;
}

/** The entity a problem's place names, if any. */
export function entityOf(path) {
    return path?.match(/^entities\.([^.]+)/)?.[1] ?? null;
}

/** The problems at a place or inside it ("entities.member.fields.name" also finds "….name.type"). */
export function problemsAt(problems, prefix) {
    return (problems ?? []).filter((problem) => problem.path === prefix || problem.path?.startsWith(`${prefix}.`));
}

/** Field types whose spec needs more than a label. */
export const TYPE_EXTRAS = { enum: 'options', belongs_to: 'entity', text: 'max' };

/** A new field of a type, with what that type needs. */
export function blankField(type = 'text') {
    const field = { type, label: blankLabel() };
    if (type === 'enum') field.options = { first: blankLabel() };
    return field;
}

/** A field changed to another type: keeps its label and required, drops what the old type needed. */
export function retype(field, type, entities) {
    const next = { type, label: field.label ?? blankLabel(), ...(field.required ? { required: true } : {}) };
    if (type === 'enum') next.options = field.options ?? { first: blankLabel() };
    if (type === 'belongs_to') next.entity = field.entity ?? entities[0] ?? '';
    if (type === 'text' && field.max) next.max = field.max;
    return next;
}

/** A block switched on with the options it needs to be valid as far as the editor knows. */
export function blankBlock(block, entity) {
    const first = Object.keys(entity.blocks?.workflow?.transitions ?? {})[0] ?? '';
    switch (block) {
        case 'numbering':
            return { prefix: '' };
        case 'workflow':
            return {
                states: { draft: { en: 'Draft', bn: 'খসড়া' }, done: { en: 'Done', bn: 'সম্পন্ন' } },
                transitions: { finish: { from: ['draft'], to: 'done', label: { en: 'Mark done', bn: 'সম্পন্ন করুন' } } },
                locked: [],
            };
        case 'attachments':
            return { max_files: 10 };
        case 'approval':
            return { approve: first };
        case 'portal':
            return { relations: ['self'], details: [Object.keys(entity.fields ?? {})[0]].filter(Boolean) };
        case 'ledger_posting':
            return { on: first, amount: '', debit: { key: '', type: 'asset', label: blankLabel() }, credit: { key: '', type: 'income', label: blankLabel() } };
        default:
            return true;
    }
}

const swap = (list, from, to) => (Array.isArray(list) ? list.map((item) => (item === from ? to : item)) : list);

/**
 * A field renamed in its entity and everywhere the entity names it: the
 * list (title, search, filters, columns, unique), the portal's details and
 * the blocks' amount and date, and another entity's portal children.
 */
export function renameField(blueprint, entityName, from, to) {
    const entity = blueprint.entities[entityName];
    if (!entity || from === to || !NAME.test(to) || Object.hasOwn(entity.fields, to)) return false;
    entity.fields = renameKey(entity.fields, from, to);
    if (entity.title === from) entity.title = to;
    for (const key of ['search', 'filters', 'columns', 'unique']) entity[key] = swap(entity[key], from, to);
    const blocks = entity.blocks ?? {};
    if (blocks.portal && typeof blocks.portal === 'object') blocks.portal.details = swap(blocks.portal.details, from, to);
    for (const block of ['approval', 'ledger_posting']) {
        const options = blocks[block];
        if (options && typeof options === 'object') {
            if (options.amount === from) options.amount = to;
            if (options.date === from) options.date = to;
        }
    }
    for (const automation of automationsOf(entity)) {
        for (const action of automation.do ?? []) {
            if (action.action === 'set_field' && action.field === from) action.field = to;
            if (action.action === 'create_record') for (const spec of Object.values(asObject(action.fields))) if (spec?.from === from) spec.from = to;
        }
    }
    for (const other of Object.values(blueprint.entities)) {
        for (const automation of automationsOf(other)) {
            for (const action of automation.do ?? []) {
                if (action.action !== 'create_record' || action.entity !== entityName) continue;
                if (action.link === from) action.link = to;
                action.fields = renameKey(asObject(action.fields), from, to);
            }
        }
        const child = other.blocks?.portal?.children?.[entityName];
        if (child && typeof child === 'object') {
            child.details = swap(child.details, from, to);
            if (child.via === from) child.via = to;
        }
    }
    return true;
}

/** An entity renamed, with the belongs_to fields and portal children that name it. */
export function renameEntity(blueprint, from, to) {
    if (from === to || !NAME.test(to) || Object.hasOwn(blueprint.entities, to)) return false;
    blueprint.entities = renameKey(blueprint.entities, from, to);
    for (const entity of Object.values(blueprint.entities)) {
        for (const field of Object.values(entity.fields ?? {})) {
            if (field.type === 'belongs_to' && field.entity === from) field.entity = to;
        }
        const children = entity.blocks?.portal?.children;
        if (children && typeof children === 'object' && Object.hasOwn(children, from)) entity.blocks.portal.children = renameKey(children, from, to);
        for (const automation of automationsOf(entity)) {
            for (const action of automation.do ?? []) if (action.action === 'create_record' && action.entity === from) action.entity = to;
        }
    }
    return true;
}

/** A workflow state renamed in its steps, locked states and the portal's states. */
export function renameState(entity, from, to) {
    const workflow = entity.blocks?.workflow;
    if (!workflow || from === to || !NAME.test(to) || Object.hasOwn(workflow.states, to)) return false;
    workflow.states = renameKey(workflow.states, from, to);
    for (const step of Object.values(workflow.transitions)) {
        step.from = swap(step.from, from, to);
        if (step.to === from) step.to = to;
    }
    workflow.locked = swap(workflow.locked, from, to);
    if (entity.blocks.portal && typeof entity.blocks.portal === 'object') entity.blocks.portal.states = swap(entity.blocks.portal.states, from, to);
    for (const automation of automationsOf(entity)) if (automation.when?.on === 'state' && automation.when.state === from) automation.when.state = to;
    return true;
}

/** A workflow step renamed where the blocks name it (approve, reject, on, reverse_on). */
export function renameStep(entity, from, to) {
    const workflow = entity.blocks?.workflow;
    if (!workflow || from === to || !NAME.test(to) || to === 'files' || Object.hasOwn(workflow.transitions, to)) return false;
    workflow.transitions = renameKey(workflow.transitions, from, to);
    for (const [block, keys] of [['approval', ['approve', 'reject']], ['ledger_posting', ['on', 'reverse_on']]]) {
        const options = entity.blocks[block];
        if (options && typeof options === 'object') for (const key of keys) if (options[key] === from) options[key] = to;
    }
    for (const automation of automationsOf(entity)) if (automation.when?.on === 'step' && automation.when.step === from) automation.when.step = to;
    return true;
}

/** An entity's automations (VB-5d-3), a list (empty when it has none). */
export const automationsOf = (entity) => (Array.isArray(entity?.automations) ? entity.automations : []);

/** Most automations per entity and actions per automation (the generator's AutomationCheck). */
export const AUTOMATION_LIMITS = { automations: 10, actions: 5 };

/** Field types an automation can give a fixed value (others only "from" a field). */
export const VALUE_TYPES = ['text', 'long_text', 'integer', 'quantity', 'money', 'date', 'boolean', 'enum'];

/** A new action of a kind, with the first sensible choices filled in. */
export function blankAction(kind, entityName, blueprint) {
    const entity = blueprint.entities[entityName];
    if (kind === 'notify') return { action: 'notify', to: 'maker', message: blankLabel() };
    if (kind === 'create_record') {
        const target = Object.keys(blueprint.entities).find((name) => name !== entityName) ?? entityName;
        const link = Object.entries(asObject(blueprint.entities[target]?.fields)).find(([, field]) => field.type === 'belongs_to' && field.entity === entityName)?.[0];
        return { action: 'create_record', entity: target, ...(link ? { link } : {}), fields: {} };
    }
    const [field, spec] = Object.entries(asObject(entity?.fields)).find(([, item]) => VALUE_TYPES.includes(item.type) && !item.unique) ?? [''];
    return { action: 'set_field', field, value: blankValue(spec) };
}

/** A starting fixed value for a field (of its type). */
export function blankValue(field) {
    switch (field?.type) {
        case 'integer':
        case 'quantity':
        case 'money':
            return 0;
        case 'boolean':
            return true;
        case 'date':
            return 'today';
        case 'enum':
            return Object.keys(asObject(field.options))[0] ?? '';
        default:
            return '';
    }
}

/** An object, also where the server sent an empty one back as [] (PHP keeps no difference). */
export const asObject = (value) => (value && typeof value === 'object' && !Array.isArray(value) ? value : {});

/** The blueprint with each named map an object again (entities, fields, options, states, steps, children). */
export function normalize(blueprint) {
    const out = copy(blueprint ?? {});
    out.entities = asObject(out.entities);
    for (const entity of Object.values(out.entities)) {
        entity.fields = asObject(entity.fields);
        for (const field of Object.values(entity.fields)) {
            if (field.type === 'enum') field.options = asObject(field.options);
        }
        if (entity.blocks !== undefined) entity.blocks = asObject(entity.blocks);
        const workflow = entity.blocks?.workflow;
        if (workflow && typeof workflow === 'object') {
            workflow.states = asObject(workflow.states);
            workflow.transitions = asObject(workflow.transitions);
        }
        const portal = entity.blocks?.portal;
        if (portal && typeof portal === 'object' && portal.children !== undefined) portal.children = asObject(portal.children);
        for (const automation of automationsOf(entity)) {
            for (const action of automation.do ?? []) if (action.action === 'create_record') action.fields = asObject(action.fields);
        }
    }
    for (const rule of out.rules ?? []) {
        if (rule.type === 'enum') rule.options = asObject(rule.options);
    }
    return out;
}

/** A deep copy that keeps the order (blueprints are plain JSON). */
export const copy = (value) => JSON.parse(JSON.stringify(value));

/**
 * What the generated list and form of one kind of record would show (VB-3c),
 * read from the blueprint the way the generator reads it: the title is the
 * first field unless named, the columns the first four, and so on.
 */
export function previewOf(blueprint, entityName) {
    const entity = blueprint?.entities?.[entityName];
    if (!entity) return null;
    const fields = Object.entries(asObject(entity.fields)).map(([name, field]) => ({ name, ...field }));
    const names = fields.map((field) => field.name);
    const pick = (list) => (list ?? []).filter((name) => names.includes(name));
    const workflow = entity.blocks?.workflow && typeof entity.blocks.workflow === 'object' ? entity.blocks.workflow : null;
    const numbering = entity.blocks?.numbering;
    return {
        name: entityName,
        label: entity.label ?? blankLabel(),
        plural: entity.plural ?? entity.label ?? blankLabel(),
        fields,
        title: names.includes(entity.title) ? entity.title : names[0] ?? null,
        columns: entity.columns?.length ? pick(entity.columns) : names.slice(0, 4),
        search: pick(entity.search),
        filters: pick(entity.filters),
        numbered: Boolean(numbering),
        prefix: (numbering && typeof numbering === 'object' ? numbering.prefix : '') || '',
        attachments: Boolean(entity.blocks?.attachments),
        states: workflow ? Object.entries(asObject(workflow.states)).map(([key, label]) => ({ key, label: asObject(label) })) : [],
        steps: workflow ? Object.entries(asObject(workflow.transitions)).map(([key, step]) => ({ key, from: step.from ?? [], to: step.to, label: step.label ?? blankLabel() })) : [],
        locked: workflow?.locked ?? [],
    };
}

/**
 * Sample records for the preview: the same every time (no random), raw
 * values the way the API would send them (money in minor units, dates as
 * ISO days, enum and status as keys). A text names its field and row
 * ("Name 1"); `number` writes the row number in the reader's digits.
 */
export function sampleRows(blueprint, entityName, locale, count = 5, number = String) {
    const view = previewOf(blueprint, entityName);
    if (!view) return [];
    return Array.from({ length: count }, (_, index) => {
        const n = index + 1;
        const row = { id: `sample-${n}` };
        if (view.numbered) row.number = `${view.prefix ? `${view.prefix}-` : ''}${String(n).padStart(5, '0')}`;
        for (const field of view.fields) row[field.name] = sampleValue(blueprint, field, index, locale, number);
        if (view.states.length) row.status = view.states[index % view.states.length].key;
        return row;
    });
}

function sampleValue(blueprint, field, index, locale, number) {
    const n = number(index + 1);
    const label = labelOf(field.label, locale) || field.name;
    switch (field.type) {
        case 'integer':
            return (index + 1) * 10;
        case 'quantity':
            return `${index + 1}.5`;
        case 'money':
            return (index + 1) * 125000;
        case 'date':
            return new Date(Date.UTC(2026, 0, 5 + index * 7)).toISOString().slice(0, 10);
        case 'boolean':
            return index % 2 === 0;
        case 'enum': {
            const keys = Object.keys(asObject(field.options));
            return keys.length ? keys[index % keys.length] : null;
        }
        case 'belongs_to': {
            const other = blueprint.entities?.[field.entity];
            return `${labelOf(other?.label, locale) || field.entity || label} ${n}`;
        }
        case 'employee':
            return { employee: n };
        case 'long_text':
            return `${label} ${n} …`;
        default:
            return `${label} ${n}`;
    }
}

/**
 * The module map in three columns: what this module needs (and theirs),
 * this module, and the modules that need it; each node with the modules it
 * needs on the map.
 */
export function mapColumns(map) {
    const nodes = map?.nodes ?? [];
    const edges = map?.edges ?? [];
    const self = nodes.find((node) => node.is_this) ?? null;
    if (!self) return { needs: [], self: null, usedBy: [] };
    const reach = new Set();
    const walk = (key) => edges.filter((edge) => edge.from === key).forEach((edge) => {
        if (!reach.has(edge.to) && edge.to !== self.key) {
            reach.add(edge.to);
            walk(edge.to);
        }
    });
    walk(self.key);
    const withNeeds = (node) => ({ ...node, needs: edges.filter((edge) => edge.from === node.key).map((edge) => edge.to) });
    return {
        needs: nodes.filter((node) => reach.has(node.key)).map(withNeeds),
        self: withNeeds(self),
        usedBy: nodes.filter((node) => !node.is_this && !reach.has(node.key)).map(withNeeds),
    };
}

// VB-4: the AI's notes beside a draft it just made, kept for this tab only (never the description).
const aiKey = (id) => `studio-ai.${id}`;

export function rememberAiNotes(id, ai) {
    const list = (value) => (Array.isArray(value) ? value.filter((note) => typeof note === 'string' && note) : []);
    writeTabNote(aiKey(id), JSON.stringify({ assumptions: list(ai?.assumptions), questions: list(ai?.questions) }));
}

export function aiNotesOf(id) {
    try {
        const notes = JSON.parse(readTabNote(aiKey(id)) ?? 'null');
        return notes && Array.isArray(notes.assumptions) && Array.isArray(notes.questions) ? notes : null;
    } catch {
        return null;
    }
}

export const forgetAiNotes = (id) => forgetTabNote(aiKey(id));
