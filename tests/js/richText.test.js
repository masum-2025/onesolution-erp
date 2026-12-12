import { beforeAll, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import { mount } from '@vue/test-utils';
import RichText from '@/components/RichText.vue';
import RichTextInput from '@/components/RichTextInput.vue';
import { initI18n } from '@/lib/i18n';
import { parse, parseInline, plainText, safeHref } from '@/lib/markdown';
import en from '../../resources/js/locales/en/core.json';
import bn from '../../resources/js/locales/bn/core.json';

beforeAll(async () => {
    await initI18n(['en'], 'en');
});

describe('markdown (shared text formatting)', () => {
    it('reads bold, italic and links, and leaves snake_case and lone marks alone', () => {
        expect(parseInline('**বড়** and *slant* and _also_')).toEqual([
            { type: 'strong', children: [{ type: 'text', text: 'বড়' }] }, { type: 'text', text: ' and ' },
            { type: 'em', children: [{ type: 'text', text: 'slant' }] }, { type: 'text', text: ' and ' },
            { type: 'em', children: [{ type: 'text', text: 'also' }] },
        ]);
        expect(parseInline('wage_sheet_march 2 * 3 = 6')).toEqual([{ type: 'text', text: 'wage_sheet_march 2 * 3 = 6' }]);
        expect(parseInline('see [the plan](https://example.com/a?b=1) now')[1]).toEqual({ type: 'link', href: 'https://example.com/a?b=1', children: [{ type: 'text', text: 'the plan' }] });
        expect(parseInline('go to https://example.com/x.')).toEqual([
            { type: 'text', text: 'go to ' }, { type: 'link', href: 'https://example.com/x', children: [{ type: 'text', text: 'https://example.com/x' }] }, { type: 'text', text: '.' },
        ]);
        expect(parseInline('\\*not italic\\*')).toEqual([{ type: 'text', text: '*not italic*' }]);
    });

    it('opens only web and mail addresses', () => {
        expect(safeHref('javascript:alert(1)')).toBeNull();
        expect(safeHref('data:text/html,<b>')).toBeNull();
        expect(safeHref('mailto:a@b.co')).toBe('mailto:a@b.co');
        // Typed without "https://" (or it was typed over): still a web link.
        expect(safeHref('google.com')).toBe('https://google.com');
        expect(safeHref('www.example.com/a?b=1')).toBe('https://www.example.com/a?b=1');
        expect(safeHref('hello')).toBeNull();
        expect(safeHref('notes.txt')).toBe('https://notes.txt');
        expect(parseInline('[Google](google.com)')[0]).toEqual({ type: 'link', href: 'https://google.com', children: [{ type: 'text', text: 'Google' }] });
        expect(parseInline('see www.example.com')[1]).toEqual({ type: 'link', href: 'https://www.example.com', children: [{ type: 'text', text: 'www.example.com' }] });
        expect(parseInline('[x](javascript:alert(1))').some((node) => node.type === 'link')).toBe(false);
        expect(JSON.stringify(parse('[x](JavaScript:alert(1)) [y](data:text/html,x)'))).not.toContain('"link"');
    });

    it('builds paragraphs, headings and lists; inline text stays one line', () => {
        const blocks = parse('## Scope\nOne\ntwo\n\n- a\n- b\n1. c');
        expect(blocks.map((block) => block.type)).toEqual(['h', 'p', 'ul', 'ol']);
        expect(blocks[1].children).toEqual([{ type: 'text', text: 'One' }, { type: 'br' }, { type: 'text', text: 'two' }]);
        expect(blocks[2].items).toHaveLength(2);
        expect(parse('# no\n- list', { inline: true })).toEqual([{ type: 'p', children: [{ type: 'text', text: '# no - list' }] }]);
        expect(plainText('**Collect** [sheets](https://x.io)\n- a\n- b')).toBe('Collect sheets a, b');
    });
});

describe('RichText and RichTextInput', () => {
    it('shows typed HTML as text, never as elements', () => {
        const view = mount(RichText, { props: { text: '<img src=x onerror=alert(1)> **ok** [a](https://x.io)' } });
        expect(view.find('img').exists()).toBe(false);
        expect(view.text()).toContain('<img src=x onerror=alert(1)>');
        expect(view.find('strong').text()).toBe('ok');
        const link = view.find('a');
        expect(link.attributes('href')).toBe('https://x.io');
        expect(link.attributes('rel')).toBe('noopener noreferrer nofollow');
    });

    it('wraps the chosen words and marks chosen lines from the toolbar', async () => {
        const field = mount(RichTextInput, { props: { modelValue: 'hello world', 'onUpdate:modelValue': (value) => field.setProps({ modelValue: value }) }, attachTo: document.body });
        const area = field.find('textarea').element;
        area.setSelectionRange(6, 11);
        await field.find('[aria-label="Bold"]').trigger('click');
        expect(field.props('modelValue')).toBe('hello **world**');
        await nextTick();
        area.setSelectionRange(0, 0);
        await field.find('[aria-label="Bullet list"]').trigger('click');
        expect(field.props('modelValue')).toBe('- hello **world**');
        await field.find('[aria-label="Bullet list"]').trigger('click');
        expect(field.props('modelValue')).toBe('hello **world**');
        // Inline (a checklist item): bold, italic and link only.
        const one = mount(RichTextInput, { props: { modelValue: '', inline: true } });
        expect(one.findAll('[role="toolbar"] button').map((button) => button.attributes('aria-label'))).toEqual(['Bold', 'Italic', 'Link']);
        field.unmount();
    });

    it('has every text in Bangla and English', () => {
        expect(Object.keys(bn.rich_text).sort()).toEqual(Object.keys(en.rich_text).sort());
    });
});
