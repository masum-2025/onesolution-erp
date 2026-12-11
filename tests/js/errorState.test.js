import { beforeAll, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ErrorState from '@/components/ErrorState.vue';
import { initI18n } from '@/lib/i18n';

beforeAll(async () => {
    await initI18n(['en'], 'en');
});

const show = (error) => mount(ErrorState, { props: { error } });

describe('ErrorState', () => {
    it('shows what is missing and copies a request for the administrator', async () => {
        const writeText = vi.fn().mockResolvedValue();
        vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } });
        const state = show({ status: 403, code: 'permission_missing', message: 'You need it.', data: { missing: [{ key: 'payroll.run', label: 'Run payroll', module: 'Payroll' }] } });

        expect(state.text()).toContain('Permission needed');
        expect(state.text()).toContain('You need it.');
        await state.findAll('button')[0].trigger('click');
        await flushPromises();
        expect(writeText.mock.calls[0][0]).toContain('"Run payroll" (Payroll)');
        vi.unstubAllGlobals();
    });

    it('keeps other errors as they were, with no request to copy', () => {
        const state = show({ status: 500, code: null, message: 'Server problem.' });
        expect(state.text()).toContain('Could not load this');
        expect(state.findAll('button')).toHaveLength(1);
        expect(show({ status: 403, code: 'outside_unit', message: 'Elsewhere.', data: { missing: [] } }).findAll('button')).toHaveLength(1);
    });
});
