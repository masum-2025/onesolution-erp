import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { bpToPercent, cleanTag, closedMonths, fieldErrors, percentToBp, statusTone, wornPercent } from '../../Modules/FixedAssets/resources/js/lib.js';
import { moduleRoutes } from './support/moduleRoutes.js';
import en from '../../Modules/FixedAssets/resources/js/locales/en/fixed_assets.json';
import bn from '../../Modules/FixedAssets/resources/js/locales/bn/fixed_assets.json';

function keys(tree, prefix = '') {
    return Object.entries(tree).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]));
}

describe('fixed asset screens', () => {
    it('registers the register, record, lists, settings, tag sheet and portal pages behind the module', () => {
        const routes = moduleRoutes.filter((route) => route.meta.module === 'fixed_assets');
        expect(routes.map((route) => route.path)).toEqual([
            'fixed-assets', 'fixed-assets/assets/:id', 'fixed-assets/handovers', 'fixed-assets/depreciation', 'fixed-assets/disposals',
            'fixed-assets/reports', 'fixed-assets/categories', 'fixed-assets/labels', 'portal/fixed-assets/:record?',
        ]);
        expect(routes.filter((route) => route.meta.portal).map((route) => route.name)).toEqual(['fixed-assets-portal']);
        expect(routes.every((route) => route.meta.ns.includes('fixed_assets'))).toBe(true);
    });

    it('speaks Bangla and English with the same keys, and has every key the screens use', () => {
        expect(keys(bn).sort()).toEqual(keys(en).sort());
        const known = new Set(keys(en));
        const dir = join(__dirname, '../../Modules/FixedAssets/resources/js');
        const files = ['pages', 'components'].flatMap((sub) => readdirSync(join(dir, sub)).map((name) => join(dir, sub, name)));
        const used = files.flatMap((file) => [...readFileSync(file, 'utf8').matchAll(/(?<!(?:page|module): )'fixed_assets\.([a-z_.0-9]+)'/g)].map((match) => match[1]));
        // fixed_assets.furniture … are the books' posting keys a category picks, not texts.
        const postingKeys = ['furniture', 'equipment', 'vehicles', 'buildings'];
        expect(used.filter((key) => !known.has(key) && !postingKeys.includes(key))).toEqual([]);
        for (const status of ['in_use', 'in_store', 'under_repair', 'disposed']) expect(en.status[status]).toBeTruthy();
        for (const kind of ['sale', 'scrap', 'donation', 'lost']) expect(en.disposal_kind[kind]).toBeTruthy();
        for (const way of ['none', 'cash', 'bank', 'payable']) expect(bn.paid_by[way]).toBeTruthy();
        for (const tile of ['assets', 'book_value', 'handed_over', 'late_returns', 'pending_disposals', 'warranty_ending']) expect(en.reports[tile]).toBeTruthy();
        for (const page of ['register', 'asset', 'handovers', 'depreciation', 'disposals', 'reports', 'categories', 'portal']) {
            expect(en.guide[page].steps['1']).toBeTruthy();
            expect(bn.guide[page].steps['1']).toBeTruthy();
        }
    });

    it('reads a scanned QR or a typed tag the way the server does', () => {
        expect(cleanTag('asset:fa-00012')).toBe('FA-00012');
        expect(cleanTag('  ASSET:OLD-7 ')).toBe('OLD-7');
        expect(cleanTag('')).toBe('');
    });

    it('offers the finished months to post, newest first, across the new year', () => {
        expect(closedMonths('2026-01-15', 3)).toEqual(['2025-12', '2025-11', '2025-10']);
        expect(closedMonths('2026-10-28', 2)).toEqual(['2026-09', '2026-08']);
        expect(closedMonths('', 2)).toEqual([]);
    });

    it('shows how much value is lost, rates as percents and the field a refusal names', () => {
        expect(wornPercent({ cost_minor: 7200000, residual_minor: 0, accumulated_minor: 400000 })).toBe(6);
        expect(wornPercent({ cost_minor: 100, residual_minor: 100, accumulated_minor: 0 })).toBe(0);
        expect(percentToBp('২০')).toBe(2000);
        expect(percentToBp('12.5')).toBe(1250);
        expect(percentToBp('')).toBeNull();
        expect(bpToPercent(1250)).toBe('12.5');
        expect(fieldErrors({ errors: {}, message: 'Tag taken', data: { field: 'tag_no' } })).toEqual({ tag_no: ['Tag taken'] });
        expect(fieldErrors({ errors: { cost_minor: ['Required'] } })).toEqual({ cost_minor: ['Required'] });
        expect(fieldErrors({ errors: {}, message: 'Nope', data: {} })).toBeNull();
        expect(statusTone('under_repair')).toBe('warn');
    });
});
