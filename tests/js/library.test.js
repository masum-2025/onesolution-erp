import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { cleanCode, copyTone, fineTone, loanState, loanTone } from '../../Modules/Library/resources/js/lib.js';
import { moduleRoutes } from './support/moduleRoutes.js';
import en from '../../Modules/Library/resources/js/locales/en/library.json';
import bn from '../../Modules/Library/resources/js/locales/bn/library.json';

function keys(tree, prefix = '') {
    return Object.entries(tree).flatMap(([key, value]) => (typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]));
}

describe('library screens', () => {
    it('registers staff screens and the portal page behind the module, fixed paths before an id', () => {
        const routes = moduleRoutes.filter((route) => route.meta.module === 'library');
        expect(routes.map((route) => route.name)).toEqual([
            'library-desk', 'library-books', 'library-book', 'library-members', 'library-member',
            'library-loans', 'library-fines', 'library-ebooks', 'library-reports', 'library-portal',
        ]);
        expect(routes.filter((route) => route.meta.portal).map((route) => route.name)).toEqual(['library-portal']);
        // The manifest's portal page (/portal/library/{record}) and the menu's addresses open these.
        expect(routes.find((route) => route.name === 'library-portal').path).toBe('portal/library/:record?');
        expect(routes.find((route) => route.name === 'library-desk').path).toBe('library');
        expect(routes.every((route) => route.meta.ns.includes('library'))).toBe(true);
    });

    it('speaks Bangla and English with the same keys, and has every key the screens use', () => {
        expect(keys(bn).sort()).toEqual(keys(en).sort());
        const known = new Set(keys(en));
        const dir = join(__dirname, '../../Modules/Library/resources/js');
        const files = [...['pages', 'components'].flatMap((sub) => readdirSync(join(dir, sub)).map((name) => join(dir, sub, name))), join(dir, 'lib.js')];
        const used = files.flatMap((file) => [...readFileSync(file, 'utf8').matchAll(/(?<!page: |enqueueOffline\()'library\.([a-z_.0-9]+)'/g)].map((match) => match[1]));
        expect(used.filter((key) => !known.has(key))).toEqual([]);
        // Keys built from a state: every state has its words.
        for (const status of ['available', 'on_loan', 'damaged', 'lost', 'withdrawn']) expect(known.has(`copy_status.${status}`)).toBe(true);
        for (const status of ['due', 'billed', 'paid', 'waived']) expect(known.has(`fine_status.${status}`)).toBe(true);
        for (const kind of ['late', 'lost', 'damaged']) expect(known.has(`fine_kinds.${kind}`)).toBe(true);
        for (const tab of ['open', 'overdue', 'returned', 'lost']) expect(known.has(`loans.empty.${tab}`)).toBe(true);
    });

    it('has a How to guide for every page', () => {
        for (const page of ['desk', 'books', 'book', 'members', 'member', 'loans', 'fines', 'ebooks', 'reports', 'portal']) {
            expect(en.guide[page].title).toBeTruthy();
            expect(bn.guide[page].steps['1']).toBeTruthy();
        }
    });

    it('tidies a scanned code as the server reads it', () => {
        expect(cleanCode('  acc-0001 \n')).toBe('ACC-0001');
        expect(cleanCode('')).toBe('');
        expect(cleanCode('x'.repeat(80))).toHaveLength(50);
    });

    it('tells late loans from books just out, and gives each state a tone', () => {
        expect(loanState({ status: 'open', days_late: 0 })).toBe('out');
        expect(loanState({ status: 'open', days_late: 3 })).toBe('late');
        expect(loanState({ status: 'returned', days_late: 3 })).toBe('returned');
        expect(loanTone('late')).toBe('bad');
        expect(copyTone('available')).toBe('ok');
        expect(fineTone('due')).toBe('warn');
        expect(fineTone('nonsense')).toBe('neutral');
    });
});
