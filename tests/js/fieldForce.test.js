import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const queue = vi.hoisted(() => ({ waiting: [] }));
const server = vi.hoisted(() => ({ mine: vi.fn(), outlets: vi.fn(), start: vi.fn(), finish: vi.fn() }));
vi.mock('@/lib/offline', async () => {
    const { reactive } = await import('vue');
    return {
        offline: reactive({ enabled: true, pending: 0, outcomes: [] }),
        offlineWaiting: vi.fn(async (kind) => queue.waiting.filter((operation) => operation.kind === kind)),
        enqueueOffline: vi.fn(async (kind, action, data, id, version, opId) => queue.waiting.push({ kind, data, op_id: opId, made_at: new Date().toISOString() })),
        keepOfflineRecord: vi.fn(async () => null),
        offlineRecords: vi.fn(async () => []),
        syncNow: vi.fn(async () => null),
        dismissOutcome: vi.fn(),
    };
});
vi.mock('@/lib/i18n', () => ({ t: (key) => key, i18n: { locale: 'en' } }));
vi.mock('@/lib/session', () => ({ currentOrganization: () => ({ id: 'o' }), session: { me: null } }));
vi.mock('@/lib/position', () => ({ findPosition: vi.fn(async () => ({ latitude_micro: 23810331, longitude_micro: 90412521, accuracy_m: 10 })) }));
vi.mock('@/ui', async () => {
    const pass = (tag) => ({ template: `<${tag}><slot id="x" /></${tag}>` });
    return {
        AppBadge: pass('span'), AppField: pass('div'), PageFrame: pass('div'), EmptyState: pass('div'), ErrorState: pass('div'),
        AppButton: { props: ['loading', 'disabled', 'icon', 'to'], template: '<button :disabled="disabled"><slot /></button>' },
        newOpId: () => `op${(globalThis.opCount = (globalThis.opCount ?? 0) + 1)}`,
        toast: { success: vi.fn(), error: vi.fn() },
    };
});
vi.mock('../../Modules/FieldForce/resources/js/api.js', () => ({ fieldForceApi: () => server }));

import { findOutlets, metresBetween, nearestFirst, visitFlags, visitView, workingNow } from '../../Modules/FieldForce/resources/js/lib.js';
import MyVisitsPage from '../../Modules/FieldForce/resources/js/pages/MyVisitsPage.vue';

const point = { latitude_micro: 23810331, longitude_micro: 90412521 };
const rahim = { id: 'r', name: 'Rahim Store', number: 'DL-1', phone: '0171', ...point };
const karim = { id: 'k', name: 'Karim Store', number: 'DL-2', phone: null, latitude_micro: null, longitude_micro: null };
const near = { id: 'n', name: 'Near Store', number: 'DL-3', phone: null, ...point, latitude_micro: 23810431 };
const same = (ms) => new Date(ms).toISOString();

describe('Field force helpers', () => {
    it('measures like the server and puts the nearest outlet first', () => {
        expect(metresBetween(point, { ...point, latitude_micro: 23815331 })).toBe(556);
        expect(nearestFirst([karim, near, rahim], point).map((outlet) => [outlet.id, outlet.metres])).toEqual([['r', 0], ['n', 11], ['k', null]]);
        expect(nearestFirst([karim, rahim], null).map((outlet) => outlet.id)).toEqual(['k', 'r']);
        expect(findOutlets([karim, rahim], ' rahim ').map((outlet) => outlet.id)).toEqual(['r']);
    });

    it('adds the taps waiting on the phone to the server\'s visits, each once', () => {
        const start = { op_id: 'a', data: { step: 'start', dealer_id: 'r' }, made_at: '2026-10-12T04:00:00.000Z' };
        const finish = { op_id: 'b', data: { step: 'finish', visit_op_id: 'a', outcome: 'order' }, made_at: '2026-10-12T04:15:00.000Z' };
        const empty = { current: null, today: [] };
        expect(visitView(empty, [start], { r: 'Rahim Store' }, same).current).toMatchObject({ op_id: 'a', dealer_name: 'Rahim Store', waiting: true });
        const done = visitView(empty, [start, finish], {}, same);
        expect(done.current).toBeNull();
        expect(done.today).toMatchObject([{ outcome: 'order', minutes: 15 }]);

        const known = { id: '1', op_id: 'a', started_at: '2026-10-12T04:00:00Z', ended_at: null };
        expect(visitView({ current: known, today: [known] }, [start], {}, same)).toEqual({ current: known, today: [known] });
    });

    it('knows whether work runs and what a supervisor should look at', () => {
        expect(workingNow(false, [{ data: { step: 'in' } }])).toBe(true);
        expect(workingNow(true, [{ data: { step: 'break' } }])).toBe(false);
        expect(workingNow(true, [])).toBe(true);
        expect(visitFlags({ place_check: 'far', is_short: true })).toEqual(['far', 'short']);
        expect(visitFlags({ place_check: 'matched', is_short: false })).toEqual([]);
    });
});

describe('My visits', () => {
    const state = (extra = {}) => ({ data: { working: true, current: null, today: [], radius_m: 100, location_required: false, timezone: 'UTC', server_now: new Date().toISOString(), ...extra } });
    const open = async () => {
        const wrapper = mount(MyVisitsPage);
        await flushPromises();
        return wrapper;
    };
    const press = async (wrapper, label) => {
        await wrapper.findAll('button').find((button) => button.text().includes(label)).trigger('click');
        await flushPromises();
    };

    beforeEach(() => {
        vi.clearAllMocks();
        queue.waiting = [];
        server.mine.mockResolvedValue(state());
        server.outlets.mockResolvedValue({ data: [rahim], meta: { more: false } });
    });

    it('asks to start the timer first', async () => {
        server.mine.mockResolvedValue(state({ working: false }));
        const wrapper = await open();
        expect(wrapper.text()).toContain('field_force.me.not_working');
        expect(wrapper.text()).not.toContain('field_force.me.start');
        wrapper.unmount();
    });

    it('starts a visit with the place, and ends it with a result', async () => {
        const wrapper = await open();
        const visit = { id: '1', op_id: 'a', dealer_id: 'r', dealer_name: 'Rahim Store', started_at: new Date().toISOString(), ended_at: null, outcome: null, distance_m: 0 };
        server.start.mockImplementation(async () => server.mine.mockResolvedValue(state({ current: visit, today: [visit] })));
        await press(wrapper, 'field_force.me.start');
        expect(server.start).toHaveBeenCalledWith({ op_id: expect.any(String), dealer_id: 'r', ...point, accuracy_m: 10 });

        await wrapper.find('input[value=no_order]').setValue();
        server.finish.mockResolvedValue({});
        await press(wrapper, 'field_force.me.finish');
        expect(server.finish).toHaveBeenCalledWith('1', { op_id: expect.any(String), outcome: 'no_order', note: null });
        wrapper.unmount();
    });

    it('keeps a visit whose request failed under the same op_id, and its end behind it', async () => {
        const wrapper = await open();
        server.start.mockRejectedValue(Object.assign(new Error('x'), { code: 'network' }));
        await press(wrapper, 'field_force.me.start');
        const opId = server.start.mock.calls[0][0].op_id;
        expect(queue.waiting).toMatchObject([{ op_id: opId, data: { step: 'start', dealer_id: 'r' } }]);

        await wrapper.find('input[value=order]').setValue();
        await press(wrapper, 'field_force.me.finish');
        expect(server.finish).not.toHaveBeenCalled();
        expect(queue.waiting[1].data).toMatchObject({ step: 'finish', visit_op_id: opId, outcome: 'order' });
        wrapper.unmount();
    });
});
