/**
 * The small, safe text formatting of the shared editor (RichTextInput) and
 * its reader (RichText). Text is stored as plain text with a few marks, so
 * old text, exports, print and offline copies stay plain:
 *
 *   **bold**   *italic* or _italic_   [words](https://…)   https://… on its own
 *   # / ## / ### heading     - or * bullet     1. numbered     blank line: new paragraph
 *   {red}words{/red}  (one of COLORS: readable in light and dark themes)
 *
 * Pasted text keeps its links, bold, italic, headings, lists and colours:
 * htmlToMarkdown() turns the copied page's HTML into these marks (colours to
 * the nearest of COLORS; black and white stay plain).
 *
 * parse() gives a small tree that RichText turns into Vue elements: never
 * HTML strings, so nothing typed can run as code. Links open only http,
 * https and mailto addresses. "inline" text (a checklist item) keeps only
 * bold, italic, colours and links on one line.
 */

export const COLORS = ['red', 'orange', 'green', 'blue', 'purple', 'gray'];
const COLOR_MARK = new RegExp(`^\\{(${COLORS.join('|')})\\}`);

const SAFE_LINK = /^(https?:\/\/|mailto:)[^\s<>"']+$/i;
const BARE_URL = /^(https?:\/\/|www\.)[^\s<>"']+/i;
// An address typed without "https://": www.example.com, example.com/page, ঢাকা.বাংলা
const NO_SCHEME = /^(www\.)?[\p{L}\p{N}-]+(\.[\p{L}\p{N}-]+)*\.[\p{L}]{2,}(:\d+)?([/?#][^\s<>"']*)?$/u;
const WORD = /[\p{L}\p{N}]/u;

export function safeHref(url) {
    const value = String(url ?? '').trim();
    if (SAFE_LINK.test(value)) return value;
    // Typed without "https://" (or the "https://" was typed over): the web address it names.
    return NO_SCHEME.test(value) ? `https://${value}` : null;
}

/** Whether typed words are a web address (the link button then uses them as the address). */
export function looksLikeAddress(text) {
    return safeHref(text) !== null && !/\s/.test(text.trim()) && !String(text).trim().startsWith('mailto:');
}

/**
 * Inline marks of one piece of text.
 * @returns {Array<{type: 'text', text: string} | {type: 'strong'|'em', children: Array} | {type: 'link', href: string, children: Array} | {type: 'br'}>}
 */
export function parseInline(text, { links = true, depth = 0 } = {}) {
    const out = [];
    let buffer = '';
    const flush = () => {
        if (buffer) out.push({ type: 'text', text: buffer });
        buffer = '';
    };
    let i = 0;
    while (i < text.length) {
        const ch = text[i];
        const rest = text.slice(i);

        if (ch === '\\' && i + 1 < text.length && '\\*_[]()#-{}'.includes(text[i + 1])) {
            buffer += text[i + 1];
            i += 2;
            continue;
        }
        if (ch === '\n') {
            flush();
            out.push({ type: 'br' });
            i += 1;
            continue;
        }
        if (depth < 4 && ch === '{') {
            const color = rest.match(COLOR_MARK)?.[1];
            const end = color ? text.indexOf(`{/${color}}`, i + color.length + 2) : -1;
            if (end > -1) {
                flush();
                out.push({ type: 'color', color, children: parseInline(text.slice(i + color.length + 2, end), { links, depth: depth + 1 }) });
                i = end + color.length + 3;
                continue;
            }
        }
        if (depth < 4 && rest.startsWith('**')) {
            const end = text.indexOf('**', i + 2);
            if (end > i + 2) {
                flush();
                out.push({ type: 'strong', children: parseInline(text.slice(i + 2, end), { links, depth: depth + 1 }) });
                i = end + 2;
                continue;
            }
        }
        if (depth < 4 && (ch === '*' || ch === '_') && text[i + 1] !== ch && text[i + 1] !== ' ' && text[i + 1] !== undefined) {
            // "_" only at a word's edge, so snake_case and 2_000 stay as typed.
            const opens = ch === '*' || !WORD.test(text[i - 1] ?? '');
            let end = opens ? text.indexOf(ch, i + 1) : -1;
            while (end > -1 && ch === '_' && WORD.test(text[end + 1] ?? '')) end = text.indexOf(ch, end + 1);
            if (end > i + 1 && text[end - 1] !== ' ') {
                flush();
                out.push({ type: 'em', children: parseInline(text.slice(i + 1, end), { links, depth: depth + 1 }) });
                i = end + 1;
                continue;
            }
        }
        if (links && ch === '[') {
            const close = text.indexOf('](', i + 1);
            const end = close > -1 ? text.indexOf(')', close + 2) : -1;
            if (close > i + 1 && end > close + 2) {
                const href = safeHref(text.slice(close + 2, end));
                if (href) {
                    flush();
                    out.push({ type: 'link', href, children: parseInline(text.slice(i + 1, close), { links: false, depth: depth + 1 }) });
                    i = end + 1;
                    continue;
                }
            }
        }
        if (links && 'hHwW'.includes(ch) && !WORD.test(text[i - 1] ?? '')) {
            const match = rest.match(BARE_URL);
            if (match) {
                const url = match[0].replace(/[.,;:!?)]+$/, '');
                flush();
                out.push({ type: 'link', href: safeHref(url) ?? url, children: [{ type: 'text', text: url }] });
                i += url.length;
                continue;
            }
        }
        buffer += ch;
        i += 1;
    }
    flush();
    return out;
}

/**
 * Blocks of a longer text: paragraphs, headings and lists.
 * @returns {Array<{type: 'p', children: Array} | {type: 'h', level: number, children: Array} | {type: 'ul'|'ol', items: Array<Array>}>}
 */
export function parse(text, { inline = false } = {}) {
    const value = String(text ?? '').replace(/\r\n?/g, '\n');
    if (inline) return value.trim() ? [{ type: 'p', children: parseInline(value.replace(/\n+/g, ' ')) }] : [];

    const blocks = [];
    let paragraph = [];
    let list = null;
    const endParagraph = () => {
        if (paragraph.length) blocks.push({ type: 'p', children: parseInline(paragraph.join('\n')) });
        paragraph = [];
    };
    const endList = () => {
        if (list) blocks.push(list);
        list = null;
    };
    for (const line of value.split('\n')) {
        const heading = line.match(/^(#{1,3})\s+(.+)$/);
        const bullet = line.match(/^\s*[-*•]\s+(.+)$/);
        const numbered = line.match(/^\s*\d{1,3}[.)]\s+(.+)$/);
        if (!line.trim()) {
            endParagraph();
            endList();
        } else if (heading) {
            endParagraph();
            endList();
            blocks.push({ type: 'h', level: heading[1].length, children: parseInline(heading[2]) });
        } else if (bullet || numbered) {
            endParagraph();
            const type = bullet ? 'ul' : 'ol';
            if (list?.type !== type) {
                endList();
                list = { type, items: [] };
            }
            list.items.push(parseInline((bullet ?? numbered)[1]));
        } else {
            endList();
            paragraph.push(line);
        }
    }
    endParagraph();
    endList();
    return blocks;
}

/** The words only, without marks (labels, titles, search). */
export function plainText(text) {
    const words = (nodes) => nodes.map((node) => (node.type === 'text' ? node.text : node.type === 'br' ? ' ' : words(node.children))).join('');
    return parse(text).map((block) => (block.items ? block.items.map(words).join(', ') : words(block.children))).join(' ').trim();
}

// ---- Pasting: copied HTML to these marks ----------------------------------

const NAMED = { black: [0, 0, 0], white: [255, 255, 255], red: [255, 0, 0], darkred: [139, 0, 0], maroon: [128, 0, 0], orange: [255, 165, 0], darkorange: [255, 140, 0], yellow: [255, 255, 0], gold: [255, 215, 0], green: [0, 128, 0], darkgreen: [0, 100, 0], lime: [0, 255, 0], teal: [0, 128, 128], blue: [0, 0, 255], navy: [0, 0, 128], darkblue: [0, 0, 139], purple: [128, 0, 128], violet: [238, 130, 238], magenta: [255, 0, 255], fuchsia: [255, 0, 255], gray: [128, 128, 128], grey: [128, 128, 128], silver: [192, 192, 192], brown: [165, 42, 42], crimson: [220, 20, 60], indigo: [75, 0, 130], pink: [255, 192, 203] };

/** A CSS colour (#hex, rgb(), a name) as the nearest of COLORS; null for black, white and the like. */
export function nearestColor(css) {
    const value = String(css ?? '').trim().toLowerCase();
    let rgb = NAMED[value] ?? null;
    const hex = value.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/);
    if (hex) {
        const h = hex[1].length === 3 ? hex[1].split('').map((c) => c + c).join('') : hex[1];
        rgb = [0, 2, 4].map((at) => parseInt(h.slice(at, at + 2), 16));
    }
    const fn = value.match(/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,/]+([\d.]+%?))?\s*\)$/);
    if (fn) {
        if (fn[4] !== undefined && parseFloat(fn[4]) === 0) return null;
        rgb = fn.slice(1, 4).map(Number);
    }
    if (!rgb) return null;
    const [r, g, b] = rgb.map((v) => Math.min(255, v) / 255);
    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    const light = (max + min) / 2;
    const sat = max === min ? 0 : (max - min) / (1 - Math.abs(2 * light - 1));
    if (sat < 0.2 || light < 0.12) return light > 0.3 && light < 0.8 ? 'gray' : null;
    if (light > 0.92) return null;
    let hue = 0;
    if (max === r) hue = ((g - b) / (max - min)) % 6;
    else if (max === g) hue = (b - r) / (max - min) + 2;
    else hue = (r - g) / (max - min) + 4;
    hue = (hue * 60 + 360) % 360;
    if (hue < 15 || hue >= 330) return 'red';
    if (hue < 70) return 'orange';
    if (hue < 170) return 'green';
    if (hue < 255) return 'blue';
    return 'purple';
}

const SKIP = new Set(['SCRIPT', 'STYLE', 'HEAD', 'TITLE', 'META', 'LINK', 'NOSCRIPT', 'TEMPLATE', 'IMG', 'SVG', 'IFRAME', 'OBJECT', 'EMBED', 'BUTTON', 'INPUT', 'SELECT', 'TEXTAREA']);
const BLOCK = new Set(['P', 'DIV', 'SECTION', 'ARTICLE', 'HEADER', 'FOOTER', 'MAIN', 'ASIDE', 'NAV', 'BLOCKQUOTE', 'PRE', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'UL', 'OL', 'LI', 'TABLE', 'THEAD', 'TBODY', 'TFOOT', 'TR', 'TD', 'TH', 'HR', 'DL', 'DT', 'DD', 'FIGURE', 'FIGCAPTION', 'BODY', 'HTML']);

/** Typed characters that would read as marks, kept as typed. */
function escapeText(text) {
    return text.replace(/\\/g, '\\\\').replace(/([*[\]{}])/g, '\\$1').replace(/(^|[^\p{L}\p{N}])_/gu, '$1\\_');
}

/** Marks around words, with the spaces kept outside (so "** x**" never happens). */
function around(text, before, after) {
    const match = text.match(/^(\s*)([\s\S]*?)(\s*)$/);
    return match[2] ? `${match[1]}${before}${match[2]}${after}${match[3]}` : text;
}

function looks(el) {
    const style = el.style ?? {};
    const weight = style.fontWeight;
    const tag = el.tagName;
    const boldTag = tag === 'B' || tag === 'STRONG';
    // Google Docs wraps everything in <b style="font-weight:normal">.
    const bold = weight ? (weight === 'bold' || weight === 'bolder' || Number(weight) >= 600) : boldTag;
    const italic = style.fontStyle === 'italic' || ((tag === 'I' || tag === 'EM') && style.fontStyle !== 'normal');
    const color = nearestColor(style.color || el.getAttribute?.('color'));
    return { bold, italic, color };
}

function inlineOf(node, inHeading = false) {
    if (node.nodeType === 3) return escapeText(node.nodeValue.replace(/\s+/g, ' '));
    if (node.nodeType !== 1 || SKIP.has(node.tagName)) return '';
    if (node.tagName === 'BR') return '\n';
    let text = [...node.childNodes].map((child) => inlineOf(child, inHeading)).join('');
    if (node.tagName === 'A') {
        const href = safeHref(node.getAttribute('href'));
        const words = text.replace(/\s+/g, ' ').trim();
        if (href) text = !words || words === href || `https://${words}` === href ? href : `[${words.replace(/\n/g, ' ')}](${href})`;
    }
    const { bold, italic, color } = looks(node);
    if (italic && text.trim()) text = around(text, '*', '*');
    if (bold && !inHeading && text.trim()) text = around(text, '**', '**');
    if (color && text.trim()) text = around(text, `{${color}}`, `{/${color}}`);
    return text;
}

/**
 * Copied HTML (a web page, Word, Google Docs) as text with these marks:
 * links, bold, italic, colours, headings, lists; everything else as plain
 * words. Parsed by the browser's DOMParser, which runs nothing.
 */
export function htmlToMarkdown(html, { inline = false } = {}) {
    const doc = new DOMParser().parseFromString(String(html ?? ''), 'text/html');
    const lines = [];
    let line = '';
    const flush = () => {
        const clean = line.replace(/[ \t]+\n/g, '\n').replace(/\n[ \t]+/g, '\n').trim();
        if (clean) lines.push(clean);
        line = '';
    };
    const gap = () => {
        flush();
        if (lines.length && lines[lines.length - 1] !== '') lines.push('');
    };
    const walk = (node, list = null) => {
        if (node.nodeType === 3) {
            line += inlineOf(node);
            return;
        }
        if (node.nodeType !== 1 || SKIP.has(node.tagName)) return;
        const tag = node.tagName;
        if (!BLOCK.has(tag)) {
            line += inlineOf(node);
            return;
        }
        const heading = tag.match(/^H([1-6])$/);
        if (heading) {
            gap();
            const words = inlineOf(node, true).replace(/\s+/g, ' ').trim();
            if (words) lines.push(`${'#'.repeat(Math.min(Number(heading[1]), 3))} ${words}`);
            gap();
            return;
        }
        if (tag === 'UL' || tag === 'OL') {
            flush();
            let n = 0;
            for (const child of node.children) {
                if (child.tagName !== 'LI') {
                    walk(child, list);
                    continue;
                }
                n += 1;
                const own = [...child.childNodes].filter((one) => !(one.nodeType === 1 && (one.tagName === 'UL' || one.tagName === 'OL')));
                const words = own.map((one) => (one.nodeType === 1 && BLOCK.has(one.tagName) ? inlineOf(one) : inlineOf(one))).join('').replace(/\s+/g, ' ').trim();
                if (words) lines.push(`${tag === 'OL' ? `${n}.` : '-'} ${words}`);
                for (const nested of child.children) if (nested.tagName === 'UL' || nested.tagName === 'OL') walk(nested, tag);
            }
            if (!list) gap();
            return;
        }
        if (tag === 'TR') {
            flush();
            line = [...node.children].map((cell) => inlineOf(cell).replace(/\s+/g, ' ').trim()).filter(Boolean).join(' · ');
            flush();
            return;
        }
        if (tag === 'HR') {
            gap();
            return;
        }
        if (tag === 'P' || tag === 'BLOCKQUOTE' || tag === 'PRE') gap();
        else flush();
        // A whole block in one look (a coloured paragraph): its words carry it.
        const { bold, italic, color } = looks(node);
        const start = lines.length;
        const before = line;
        line = '';
        for (const child of node.childNodes) walk(child, list);
        if ((bold || italic || color) && lines.length === start) {
            let text = line;
            if (italic) text = around(text, '*', '*');
            if (bold) text = around(text, '**', '**');
            if (color) text = around(text, `{${color}}`, `{/${color}}`);
            line = before + text;
        } else {
            line = before + line;
        }
        if (tag === 'P' || tag === 'BLOCKQUOTE' || tag === 'PRE') gap();
        else flush();
    };
    walk(doc.body);
    flush();
    let text = lines.join('\n').replace(/\n{3,}/g, '\n\n').trim();
    if (inline) text = text.split('\n').map((one) => one.replace(/^(#{1,3}|-|\d{1,3}\.)\s+/, '')).filter(Boolean).join(' ');
    return text;
}
