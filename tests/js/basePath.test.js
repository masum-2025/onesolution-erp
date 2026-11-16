import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { appUrl, basePath, resetBasePath } from '@/lib/basePath';
import { api } from '@/lib/http';
import { applyBrand, brand } from '@/lib/brand';
import { initI18n } from '@/lib/i18n';

/* SUBDIR-1: the app in a folder of its host (example.com/erp). */

function setBase(value) {
    document.querySelectorAll('meta[name="app-base"]').forEach((el) => el.remove());
    if (value !== null) {
        const meta = document.createElement('meta');
        meta.name = 'app-base';
        meta.content = value;
        document.head.appendChild(meta);
    }
    resetBasePath();
}

beforeAll(() => initI18n(['en', 'bn'], 'en'));

afterEach(() => {
    setBase(null);
    vi.restoreAllMocks();
});

describe('basePath()', () => {
    it('is empty at the root of a domain, and without the page telling', () => {
        setBase(null);
        expect(basePath()).toBe('');
        setBase('');
        expect(basePath()).toBe('');
    });

    it('reads the folder the page names, without a trailing slash', () => {
        setBase('/erp/');
        expect(basePath()).toBe('/erp');
        setBase('/clients/acme-erp');
        expect(basePath()).toBe('/clients/acme-erp');
    });

    it('ignores anything that is not a plain path', () => {
        for (const bad of ['https://evil.test', '//evil.test', 'erp', '/a b', '/x"><script>', 'javascript:alert(1)']) {
            setBase(bad);
            expect(basePath(), bad).toBe('');
        }
    });
});

describe('appUrl()', () => {
    beforeEach(() => setBase('/erp'));

    it('puts the folder in front of the app\'s own addresses', () => {
        expect(appUrl('/api/me')).toBe('/erp/api/me');
        expect(appUrl('/brand-assets/p1/mark?v=2')).toBe('/erp/brand-assets/p1/mark?v=2');
        expect(appUrl('/')).toBe('/erp/');
    });

    it('leaves full addresses, data and nothing as they are', () => {
        expect(appUrl('https://pay.example/checkout')).toBe('https://pay.example/checkout');
        expect(appUrl('//cdn.example/x.png')).toBe('//cdn.example/x.png');
        expect(appUrl('data:image/svg+xml,abc')).toBe('data:image/svg+xml,abc');
        expect(appUrl(null)).toBeNull();
    });

    it('changes nothing at the root of a domain', () => {
        setBase('');
        expect(appUrl('/api/me')).toBe('/api/me');
    });
});

describe('in a folder', () => {
    beforeEach(() => setBase('/erp'));

    it('sends API calls into the folder', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve(new Response(JSON.stringify({ ok: true }), { status: 200 })));

        await api('/api/me', { query: { page: 2 } });

        expect(fetch.mock.calls[0][0]).toBe('/erp/api/me?page=2');
    });

    it('shows the brand\'s pictures from the folder', () => {
        applyBrand({ name: 'Acme', primary_color: '#2B4C9B', logo_url: '/brand/house/logo.png', mark_url: '/brand-assets/p/mark?v=1', favicon_url: null });

        expect(brand.logo_url).toBe('/erp/brand/house/logo.png');
        expect(brand.mark_url).toBe('/erp/brand-assets/p/mark?v=1');
        expect(brand.favicon_url).toBeNull();
    });
});
