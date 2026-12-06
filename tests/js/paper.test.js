import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { initI18n, loadNamespaces } from '@/lib/i18n';
import { brand } from '@/lib/brand';
import { companyPaper, paperLines, paperUnit } from '@/lib/paper';
import { sheetHead } from '@/lib/pageExport';
import { session } from '@/lib/session';
import PaperHead from '@/components/PaperHead.vue';
import { api } from '@/lib/http';
import GeneralSettingsPage from '@/pages/settings/GeneralSettingsPage.vue';

vi.mock('@/lib/http', async (original) => ({ ...(await original()), api: vi.fn() }));

const paper = {
    company_id: 'c1', set: true, name: { en: 'Sunrise Traders', bn: 'সানরাইজ' }, address: { en: '12 Station Road\nDhaka' }, phone: '01711', email: 'a@b.test', website: null,
    registrations: [{ label: 'BIN', number: '123' }, { label: 'TIN', number: '' }], footer: { en: 'Thank you' }, logo_url: '/company-logos/c1?v=2',
};
const context = (values = {}) => ({ type: 'organization', id: 'c1', name: 'Sunrise', organization_type: 'company', paper, ...values });

beforeAll(async () => {
    await initI18n(['en'], 'en');
    await loadNamespaces(['settings', 'orgs', 'packaging']);
});
beforeEach(() => {
    // The app's brand (the platform's or a partner's) must never reach a paper.
    brand.name = 'One Solutions';
    brand.logo_url = '/brand/logo.png';
    session.me = { context: context(), can: { 'organizations.manage': true } };
});
afterEach(() => {
    session.me = null;
    brand.name = '';
    brand.logo_url = null;
});

describe('a company\'s own papers', () => {
    it('print in the paper\'s own language, or from a public answer without a session', () => {
        expect(mount(PaperHead, { props: { locale: 'bn' } }).text()).toContain('সানরাইজ');
        expect(mount(PaperHead, { props: { locale: '' } }).text()).toContain('Sunrise Traders');
        session.me = null;
        expect(mount(PaperHead, { props: { source: paper, large: true } }).text()).toContain('Sunrise Traders');
        expect(mount(PaperHead, { props: { name: 'A group' } }).text()).toBe('A group');
    });

    it('carry its logo, name and numbers, never the app\'s brand', () => {
        const head = mount(PaperHead);
        expect(head.text()).toContain('Sunrise Traders');
        expect(head.text()).toContain('BIN: 123');
        expect(head.text()).not.toContain('TIN');
        expect(head.find('img').attributes('src')).toBe('/company-logos/c1?v=2');
        expect(head.html()).not.toContain('One Solutions');

        session.me.context = context({ paper: { ...paper, logo_url: null } });
        expect(mount(PaperHead).find('img').exists()).toBe(false);
    });

    it('fall back to the given name in a group, and name the branch under its company', () => {
        session.me.context = context({ paper: null });
        const head = mount(PaperHead, { props: { name: 'Sunrise Group' } });
        expect(head.text()).toBe('Sunrise Group');
        expect(head.find('img').exists()).toBe(false);
        expect(companyPaper()).toBeNull();
        expect(paperLines()).toEqual([]);

        session.me.context = context({ id: 'b1', name: 'Uttara branch', organization_type: 'branch' });
        expect(paperUnit()).toBe('Uttara branch');
        expect(paperLines()).toEqual(['Sunrise Traders', 'Uttara branch', '12 Station Road, Dhaka', '01711 · a@b.test', 'BIN: 123']);
    });

    it('head an exported sheet only when a company is known', () => {
        expect(sheetHead([], 'Sales', 'As of today')).toEqual([]);
        const rows = sheetHead(['Sunrise', 'Dhaka'], 'Sales', 'As of today');
        expect(rows.map((row) => row[0]?.value ?? null)).toEqual(['Sunrise', 'Dhaka', 'Sales · As of today', null]);
    });
});

describe('general settings', () => {
    it('offers the country\'s numbers, and saves only the filled ones', async () => {
        const state = {
            company: { id: 'c1', name: { en: 'Sunrise' } }, can_edit: true, version: 3, name: {}, address: {}, footer: {}, phone: null, email: null, website: null,
            registrations: [], registration_labels: ['BIN', 'TIN'], show_logo: true, logo_url: null,
        };
        api.mockImplementation(async (url, options) => {
            if (url.startsWith('/api/organizations/c1/profile')) return { data: options?.method ? { ...state, version: 4, registrations: options.body.registrations } : state, message: 'Saved' };
            return { data: [], meta: { last_page: 1 } };
        });
        const page = mount(GeneralSettingsPage, { global: { stubs: { RouterLink: true, OrganizationFormDialog: true, GuideButton: true } } });
        await flushPromises();

        const numbers = page.findAll('input[placeholder="Number"]');
        expect(numbers).toHaveLength(2);
        await numbers[0].setValue(' 000123 ');
        await page.find('input[type="tel"]').setValue('01711');
        await page.find('form').trigger('submit');
        await flushPromises();

        const call = api.mock.calls.find(([, options]) => options?.method === 'PATCH');
        expect(call[1].body).toMatchObject({ base_version: 3, phone: '01711', email: null, name: {}, registrations: [{ label: 'BIN', number: '000123' }], show_logo: true });
        // The sample shows what was written.
        expect(page.text()).toContain('BIN: 000123');
    });
});
