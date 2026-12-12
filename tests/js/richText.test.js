import { beforeAll, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import { mount } from '@vue/test-utils';
import RichText from '@/components/RichText.vue';
import RichTextInput from '@/components/RichTextInput.vue';
import { initI18n } from '@/lib/i18n';
import { htmlToMarkdown, nearestColor, nearestMark, parse, parseInline, plainText, safeHref } from '@/lib/markdown';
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

describe('pasting copied pages', () => {
    it('turns a web page, Word or Google Docs into the marks', () => {
        expect(htmlToMarkdown('<h1 style="color: rgb(0, 112, 192)">Plan</h1><p>Read <a href="https://example.com/doc">this</a> and <b>sign</b> <i>today</i>.</p><ul><li>One</li><li>Two <a href="www.x.io">www.x.io</a></li></ul><ol><li>A</li><li>B</li></ol>'))
            .toBe('# {blue}Plan{/blue}\n\nRead [this](https://example.com/doc) and **sign** *today*.\n\n- One\n- Two https://www.x.io\n\n1. A\n2. B');
        // Google Docs: everything in <b style="font-weight:normal">, bold and colour in span styles, black text plain.
        expect(htmlToMarkdown('<b style="font-weight:normal" id="docs-internal-guid-1"><p><span style="color:#000000;font-weight:400">Fee is </span><span style="color:#ff0000;font-weight:700">due</span></p></b>'))
            .toBe('Fee is {red}**due**{/red}');
        // Word: a coloured paragraph, a line break, marks typed in the text kept as typed.
        expect(htmlToMarkdown('<p class="MsoNormal" style="color:green">2 * 3 = 6<br>[draft]</p>')).toBe('{green}2 \\* 3 = 6\n\\[draft\\]{/green}');
        expect(parse(htmlToMarkdown('<p>2 * 3 [draft] wage_sheet</p>'))[0].children).toEqual([{ type: 'text', text: '2 * 3 [draft] wage_sheet' }]);
        // One line (a checklist item): no headings or list marks.
        expect(htmlToMarkdown('<h2>Collect</h2><ul><li><a href="https://x.io">sheets</a></li></ul>', { inline: true })).toBe('Collect [sheets](https://x.io)');
    });

    it('keeps colours written in any CSS form, and colours set on an outer part', () => {
        // This app and many sites write oklch(); others hsl(), lab() or rgb with spaces.
        expect(htmlToMarkdown('<h2 style="color: oklch(0.505 0.213 27.518)">Late fees</h2>')).toBe('## {red}Late fees{/red}');
        expect(htmlToMarkdown('<p><span style="color:hsl(120 60% 35%)">paid</span> <span style="color: lab(40 -10 -45)">due</span></p>')).toBe('{green}paid{/green} {blue}due{/blue}');
        // The colour on a section or a table cell reaches the heading and words inside; black inside stays plain.
        expect(htmlToMarkdown('<div style="color:#c00000"><h3>Warning</h3><p>Pay by Friday</p></div>')).toBe('### {red}Warning{/red}\n\n{red}Pay by Friday{/red}');
        expect(htmlToMarkdown('<div style="color:#0070c0"><p>All <span style="color:#000">but</span> this</p></div>')).toBe('{blue}All but this{/blue}');
        expect(htmlToMarkdown('<ul style="color:green"><li>One</li></ul><table><tr><td style="color:purple">A</td><td>B</td></tr></table>')).toBe('- {green}One{/green}\n\n{purple}A{/purple} · B');
    });

    it('keeps highlights behind words, never a page\'s own background', () => {
        // Google Docs, Word (mso-highlight / background shorthand), <mark>.
        expect(htmlToMarkdown('<p><span style="background-color:#ffff00">check</span> this</p>')).toBe('{mark-yellow}check{/mark-yellow} this');
        expect(htmlToMarkdown("<p class=MsoNormal><span style='background:lime;mso-highlight:lime'>ok</span></p>")).toBe('{mark-green}ok{/mark-green}');
        expect(htmlToMarkdown('<p><mark>new</mark> and <span style="background: #ffc000 none">soon</span></p>')).toBe('{mark-yellow}new{/mark-yellow} and {mark-orange}soon{/mark-orange}');
        // Colour and highlight together.
        expect(htmlToMarkdown('<p><span style="color:#c00000;background-color:yellow">late</span></p>')).toBe('{mark-yellow}{red}late{/red}{/mark-yellow}');
        // White, grey and dark backgrounds (the page, a code box, a dark button) are not highlights.
        expect(htmlToMarkdown('<div style="background-color:#ffffff"><p style="background:#f3f4f6">Plain</p><span style="background:#111827;color:#fff">Go</span></div>')).toBe('Plain\n\nGo');
        expect(['#ffff00', 'lime', '#00b0f0', '#ff99cc', '#ffc000', 'white', '#f5f5f5', '#1f2937', 'transparent'].map(nearestMark))
            .toEqual(['yellow', 'green', 'blue', 'pink', 'orange', null, null, null, null]);
    });

    it('drops what could run, and links only to safe addresses', () => {
        const text = htmlToMarkdown('<script>alert(1)</script><style>p{}</style><p onclick="x()">Hi <a href="javascript:alert(1)">there</a><img src=x onerror="alert(1)"></p>');
        expect(text).toBe('Hi there');
        expect(JSON.stringify(parse(text))).not.toContain('link');
    });

    it('puts any colour to the nearest readable one', () => {
        expect(['#c00000', 'rgb(0, 176, 80)', '#0070c0', 'darkorange', '#7030a0', '#808080', '#000', 'white', 'rgba(255,0,0,0)', 'nonsense'].map(nearestColor))
            .toEqual(['red', 'green', 'blue', 'orange', 'purple', 'gray', null, null, null, null]);
        expect(['oklch(0.627 0.194 149.214)', 'oklch(48.8% 0.243 264.376)', 'oklch(0.21 0.006 285.885)', 'hsl(30, 100%, 45%)', 'rgb(124 58 237 / 1)', 'color(srgb 0.8 0 0)', 'oklch(0.5 0.2 30 / 0)'].map(nearestColor))
            .toEqual(['green', 'blue', null, 'orange', 'purple', 'red', null]);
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
        expect(one.findAll('[role="toolbar"] button').map((button) => button.attributes('aria-label'))).toEqual(['Bold', 'Italic', 'Link', 'Colour', 'Highlight']);
        field.unmount();
    });

    it('keeps links, headings, lists and colours of pasted text', async () => {
        const field = mount(RichTextInput, { props: { modelValue: 'Intro ', 'onUpdate:modelValue': (value) => field.setProps({ modelValue: value }) }, attachTo: document.body });
        const area = field.find('textarea').element;
        area.setSelectionRange(6, 6);
        const html = '<h2 style="color:#c00000">Scope</h2><p>See <a href="https://example.com">the site</a></p>';
        await field.find('textarea').trigger('paste', { clipboardData: { getData: (kind) => (kind === 'text/html' ? html : 'Scope See the site') } });
        expect(field.props('modelValue')).toBe('Intro ## {red}Scope{/red}\n\nSee [the site](https://example.com)');
        // The colour button: the chosen words in a colour.
        await field.setProps({ modelValue: 'late fee' });
        area.setSelectionRange(0, 4);
        await field.find('[aria-label="Colour"]').trigger('click');
        await field.find('[aria-label="Green"]').trigger('click');
        expect(field.props('modelValue')).toBe('{green}late{/green} fee');
        const shown = mount(RichText, { props: { text: field.props('modelValue') } });
        expect(shown.find('span.text-green-700').text()).toBe('late');
        field.unmount();
    });

    it('shows and gives highlights', async () => {
        const shown = mount(RichText, { props: { text: '{mark-yellow}due **now**{/mark-yellow}' } });
        expect(shown.find('mark').classes()).toContain('bg-yellow-200');
        expect(shown.find('mark strong').text()).toBe('now');
        const field = mount(RichTextInput, { props: { modelValue: 'pay fee', 'onUpdate:modelValue': (value) => field.setProps({ modelValue: value }) }, attachTo: document.body });
        const area = field.find('textarea').element;
        area.setSelectionRange(4, 7);
        await field.find('[aria-label="Highlight"]').trigger('click');
        await field.find('[aria-label="Pink highlight"]').trigger('click');
        expect(field.props('modelValue')).toBe('pay {mark-pink}fee{/mark-pink}');
        await nextTick();
        area.setSelectionRange(0, field.props('modelValue').length);
        await field.find('[aria-label="Highlight"]').trigger('click');
        await field.find('[aria-label="No highlight"]').trigger('click');
        expect(field.props('modelValue')).toBe('pay fee');
        field.unmount();
    });

    it('has every text in Bangla and English', () => {
        expect(Object.keys(bn.rich_text).sort()).toEqual(Object.keys(en.rich_text).sort());
    });
});
