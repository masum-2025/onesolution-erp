import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const queue = vi.hoisted(() => ({ waiting: [] }));
vi.mock('@/lib/offline', async () => {
    const { reactive } = await import('vue');
    return {
        offline: reactive({ enabled: true, pending: 0, outcomes: [] }),
        offlineWaiting: vi.fn(async () => [...queue.waiting]),
        enqueueOffline: vi.fn(async (kind, action, data) => queue.waiting.push({ kind, data, made_at: new Date().toISOString() })),
        syncNow: vi.fn(async () => null),
        dismissOutcome: vi.fn(),
    };
});
vi.mock('@/lib/dialogs', () => ({ confirmAction: vi.fn(async () => ({})) }));
vi.mock('@/lib/i18n', () => ({ t: (key) => key, i18n: { locale: 'en' } }));

import { enqueueOffline, syncNow } from '@/lib/offline';
import TimerPanel from '../../Modules/Attendance/resources/js/components/TimerPanel.vue';
import TimerReviewDialog from '../../Modules/Attendance/resources/js/components/TimerReviewDialog.vue';

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();
const running = () => ({ id: 'a', status: 'running', started_at: iso(65), ended_at: null, break_started_at: null, break_seconds: 0, worked_minutes: 0 });
const state = (current = null) => ({
    enabled: true, can_punch: true, current, today: current ? [current] : [], stopped: [], max_minutes: 720, full_day_minutes: 480,
    location_required: false, location_recorded: false, timezone: 'UTC', server_now: iso(0), offset: 0,
});
const press = async (wrapper, label) => {
    await wrapper.findAll('button').find((button) => button.text().includes(label)).trigger('click');
    await flushPromises();
};

describe('The timer panel', () => {
    beforeEach(() => {
        queue.waiting = [];
        vi.clearAllMocks();
    });

    it('shows the running clock and sends a break', async () => {
        const tapTimer = vi.fn(async () => ({}));
        const wrapper = mount(TimerPanel, { props: { state: state(running()), attendance: { tapTimer } } });
        await flushPromises();
        expect(wrapper.find('[role=timer]').text()).toMatch(/^01:05:0\d$/);
        await press(wrapper, 'attendance.timer.break');
        expect(tapTimer).toHaveBeenCalledWith('break', { op_id: expect.any(String) });
        expect(wrapper.emitted('changed')).toHaveLength(1);
        wrapper.unmount();
    });

    it('keeps a tap whose request failed under the same op_id, and later taps behind it', async () => {
        const tapTimer = vi.fn(async () => {
            throw Object.assign(new Error('network'), { code: 'network' });
        });
        const wrapper = mount(TimerPanel, { props: { state: state(), attendance: { tapTimer } } });
        await flushPromises();
        await press(wrapper, 'attendance.timer.in');
        expect(enqueueOffline).toHaveBeenCalledWith('attendance.timer', 'create', { step: 'in' }, null, null, tapTimer.mock.calls[0][1].op_id);
        expect(wrapper.text()).toContain('attendance.timer.status.running');

        await press(wrapper, 'attendance.timer.out');
        expect(syncNow).toHaveBeenCalled();
        expect(tapTimer).toHaveBeenCalledTimes(1);
        expect(queue.waiting.map((item) => item.data.step)).toEqual(['in', 'out']);
        wrapper.unmount();
    });
});

describe('Settling a timer', () => {
    it('asks for the end of a held timer and a reason, then sends them', async () => {
        const reviewTimer = vi.fn(async () => ({}));
        const marks = [{ step: 'in', marked_at: '2026-10-12T03:00:00Z', source: 'self', accuracy_m: 30, distance_m: null, latitude_micro: 23810331, longitude_micro: 90412521 }];
        const timer = { ...running(), status: 'held', ended_at: '2026-10-12T15:00:00Z', version: 2, employee_name: 'Rafiq', marks };
        const wrapper = mount(TimerReviewDialog, { props: { timer, attendance: { reviewTimer }, zone: 'Asia/Dhaka' }, global: { stubs: { teleport: true } } });
        await flushPromises();
        expect(wrapper.find('a').attributes('href')).toContain('mlat=23.810331&mlon=90.412521');
        const end = wrapper.find('input[type=datetime-local]');
        expect(end.element.value).toBe('');
        await end.setValue('2026-10-12T18:00');
        await wrapper.find('input[maxlength="300"]').setValue('Left at six');
        await wrapper.find('form').trigger('submit');
        await flushPromises();
        expect(reviewTimer).toHaveBeenCalledWith('a', { base_version: 2, action: 'approve', reason: 'Left at six', ended_at: '2026-10-12T18:00' });
        expect(wrapper.emitted('done')).toHaveLength(1);
    });
});
