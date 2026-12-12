/**
 * The small, safe text formatting of the shared editor (RichTextInput) and
 * its reader (RichText). Text is stored as plain text with a few marks, so
 * old text, exports, print and offline copies stay plain:
 *
 *   **bold**   *italic* or _italic_   [words](https://…)   https://… on its own
 *   # / ## / ### heading     - or * bullet     1. numbered     blank line: new paragraph
 *   {red}words{/red}  (one of COLORS: readable in light and dark themes)
 *   {mark-yellow}words{/mark-yellow}  (a highlight behind the words, one of MARKS)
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
export const MARKS = ['yellow', 'green', 'blue', 'pink', 'orange'];
const COLOR_MARK = new RegExp(`^\\{(${COLORS.join('|')}|mark-(?:${MARKS.join('|')}))\\}`);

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
                const children = parseInline(text.slice(i + color.length + 2, end), { links, depth: depth + 1 });
                out.push(color.startsWith('mark-') ? { type: 'mark', color: color.slice(5), children } : { type: 'color', color, children });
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

/** Numbers of a CSS colour function: "50% 0.2 30deg / 0.5" → [[50, '%'], [0.2, ''], [30, 'deg']] and the alpha. */
function numbers(inside) {
    const [main, alpha] = inside.split('/');
    const list = main.replace(/,/g, ' ').trim().split(/\s+/).map((part) => {
        if (part === 'none') return [0, ''];
        const match = part.match(/^(-?[\d.]+(?:e-?\d+)?)(%|deg|rad|turn)?$/i);
        return match ? [Number(match[1]), (match[2] ?? '').toLowerCase()] : [NaN, ''];
    });
    let a = 1;
    // Colour maths, not money; Number (not parseFloat) keeps the no-float-money check simple.
    if (alpha !== undefined) {
        const text = alpha.trim();
        a = text.endsWith('%') ? Number(text.slice(0, -1)) / 100 : Number(text);
    }
    else if (list.length === 4) a = list[3][1] === '%' ? list[3][0] / 100 : list[3][0];
    return { list: list.slice(0, 3), alpha: a };
}
const degrees = ([value, unit]) => (unit === 'rad' ? (value * 180) / Math.PI : unit === 'turn' ? value * 360 : value);
const gamma = (x) => (x <= 0.0031308 ? 12.92 * x : 1.055 * Math.pow(Math.max(x, 0), 1 / 2.4) - 0.055);
const toByte = (x) => Math.round(Math.min(1, Math.max(0, x)) * 255);

function fromOklab(L, a, b) {
    const l = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const m = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s = (L - 0.0894841775 * a - 1.291485548 * b) ** 3;
    return [4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s, -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s, -0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s].map((x) => toByte(gamma(x)));
}
function fromLab(L, a, b) {
    const fy = (L + 16) / 116;
    const back = (t) => (t ** 3 > 0.008856 ? t ** 3 : (116 * t - 16) / 903.3);
    const X = 0.96422 * back(fy + a / 500);
    const Y = L > 8 ? fy ** 3 : L / 903.3;
    const Z = 0.82521 * back(fy - b / 200);
    return [3.1338561 * X - 1.6168667 * Y - 0.4906146 * Z, -0.9787684 * X + 1.9161415 * Y + 0.033454 * Z, 0.0719453 * X - 0.2289914 * Y + 1.4052427 * Z].map((x) => toByte(gamma(x)));
}
function fromHsl(h, s, l) {
    const k = (n) => (n + h / 30) % 12;
    const a = s * Math.min(l, 1 - l);
    return [0, 8, 4].map((n) => toByte(l - a * Math.max(-1, Math.min(k(n) - 3, 9 - k(n), 1))));
}

/** Any CSS colour as [r, g, b] (0–255), or null when unknown or see-through. */
export function cssToRgb(css) {
    const value = String(css ?? '').trim().toLowerCase().replace(/\s*!important$/, '');
    if (NAMED[value]) return NAMED[value];
    const hex = value.match(/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/);
    if (hex) {
        const h = hex[1].length <= 4 ? hex[1].split('').map((c) => c + c).join('') : hex[1];
        if (h.length === 8 && parseInt(h.slice(6), 16) === 0) return null;
        return [0, 2, 4].map((at) => parseInt(h.slice(at, at + 2), 16));
    }
    const fn = value.match(/^([a-z-]+)\((.*)\)$/);
    if (!fn) return null;
    const { list, alpha } = numbers(fn[2].replace(/^(srgb|srgb-linear|display-p3|a98-rgb|rec2020)\s+/, ''));
    if (alpha === 0 || list.length < 3 || list.some(([n]) => Number.isNaN(n))) return null;
    const pct = ([n, unit], whole) => (unit === '%' ? n / 100 : n / whole);
    switch (fn[1]) {
        case 'rgb':
        case 'rgba':
            return list.map(([n, unit]) => toByte(unit === '%' ? n / 100 : n / 255));
        case 'hsl':
        case 'hsla':
            return fromHsl(degrees(list[0]), pct(list[1], 100), pct(list[2], 100));
        case 'oklch': {
            const h = (degrees(list[2]) * Math.PI) / 180;
            const c = list[1][1] === '%' ? (list[1][0] / 100) * 0.4 : list[1][0];
            return fromOklab(pct(list[0], 1), c * Math.cos(h), c * Math.sin(h));
        }
        case 'oklab':
            return fromOklab(pct(list[0], 1), list[1][1] === '%' ? (list[1][0] / 100) * 0.4 : list[1][0], list[2][1] === '%' ? (list[2][0] / 100) * 0.4 : list[2][0]);
        case 'lab':
            return fromLab(list[0][0], list[1][0], list[2][0]);
        case 'lch': {
            const h = (degrees(list[2]) * Math.PI) / 180;
            return fromLab(list[0][0], list[1][0] * Math.cos(h), list[1][0] * Math.sin(h));
        }
        case 'color':
            return list.map(([n, unit]) => toByte(unit === '%' ? n / 100 : n));
        default:
            return null;
    }
}

/** A CSS colour (#hex, rgb(), hsl(), oklch(), lab(), a name…) as the nearest of COLORS; null for black, white and the like. */
export function nearestColor(css) {
    const rgb = cssToRgb(css);
    if (!rgb) return null;
    const [r, g, b] = rgb.map((v) => v / 255);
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

/**
 * A background colour as the nearest highlight of MARKS; null for white,
 * grey and dark backgrounds (a page's own background is not a highlight).
 */
export function nearestMark(css) {
    const rgb = cssToRgb(css);
    if (!rgb) return null;
    const [r, g, b] = rgb.map((v) => v / 255);
    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    const light = (max + min) / 2;
    const sat = max === min ? 0 : (max - min) / (1 - Math.abs(2 * light - 1));
    if (sat < 0.25 || light < 0.3 || light > 0.96) return null;
    let hue = 0;
    if (max === r) hue = ((g - b) / (max - min)) % 6;
    else if (max === g) hue = (b - r) / (max - min) + 2;
    else hue = (r - g) / (max - min) + 4;
    hue = (hue * 60 + 360) % 360;
    if (hue < 15 || hue >= 300) return 'pink';
    if (hue < 50) return 'orange';
    if (hue < 75) return 'yellow';
    if (hue < 170) return 'green';
    if (hue < 260) return 'blue';
    return 'pink';
}

/** The highlight written on an element: background(-color), Word's mso-highlight, or <mark>. */
function ownBackground(el) {
    const style = el.getAttribute?.('style') ?? '';
    const pick = (name) => style.match(new RegExp(`(?:^|;)\\s*${name}\\s*:\\s*([^;]+)`, 'i'))?.[1].trim() ?? null;
    const highlight = pick('mso-highlight');
    if (highlight) return highlight;
    const color = pick('background-color');
    if (color) return color;
    const shorthand = pick('background');
    if (shorthand) {
        // "yellow", "#ff0 none", "rgb(255, 255, 0) url(...)": the colour in it.
        const token = shorthand.match(/#[0-9a-f]{3,8}\b|(?:rgba?|hsla?|oklch|oklab|lab|lch|color)\([^)]*\)|\b[a-z]+\b/i);
        return token ? token[0] : shorthand;
    }
    return el.tagName === 'MARK' ? 'yellow' : null;
}

/** The colour written in an element's own style attribute (or <font color>), as typed. */
function ownColor(el) {
    const style = el.getAttribute?.('style') ?? '';
    const match = style.match(/(?:^|;)\s*color\s*:\s*([^;]+)/i);
    return match ? match[1].trim() : (el.getAttribute?.('color') ?? null);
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
    const written = ownColor(el);
    const background = ownBackground(el);
    // Written but black or white: "no colour" here, even inside a coloured part (the same for backgrounds).
    return { bold, italic, color: nearestColor(written), written: written !== null, mark: nearestMark(background), marked: background !== null };
}

const paint = (text, color) => (color && text.trim() ? around(text, `{${color}}`, `{/${color}}`) : text);
const highlight = (text, mark) => paint(text, mark ? `mark-${mark}` : null);
/** The colour and highlight inside an element: its own when written, else those around it. */
const within = (mine, around) => ({ color: mine.written ? mine.color : around.color, mark: mine.marked ? mine.mark : around.mark });
const NONE = { color: null, mark: null };

/**
 * One element's words with their marks. `inherited`: the colour already
 * painted around them (from the line or the block they are in), so it is
 * not written again; an element's own colour differing from it is.
 */
function inlineOf(node, inherited = NONE, inHeading = false) {
    if (node.nodeType === 3) return escapeText(node.nodeValue.replace(/\s+/g, ' '));
    if (node.nodeType !== 1 || SKIP.has(node.tagName)) return '';
    if (node.tagName === 'BR') return '\n';
    const mine = looks(node);
    const { bold, italic } = mine;
    const here = within(mine, inherited);
    let text = [...node.childNodes].map((child) => inlineOf(child, here, inHeading)).join('');
    if (node.tagName === 'A') {
        const href = safeHref(node.getAttribute('href'));
        const words = text.replace(/\s+/g, ' ').trim();
        if (href) text = !words || words === href || `https://${words}` === href ? href : `[${words.replace(/\n/g, ' ')}](${href})`;
    }
    if (italic && text.trim()) text = around(text, '*', '*');
    if (bold && !inHeading && text.trim()) text = around(text, '**', '**');
    if (mine.written && mine.color && mine.color !== inherited.color) text = paint(text, mine.color);
    if (mine.marked && mine.mark && mine.mark !== inherited.mark) text = highlight(text, mine.mark);
    return text;
}

/**
 * Copied HTML (a web page, Word, Google Docs) as text with these marks:
 * links, bold, italic, colours, headings, lists; everything else as plain
 * words. A colour set on an outer part (a section, a table cell) carries
 * to the words inside it. Parsed by the browser's DOMParser, which runs
 * nothing.
 */
export function htmlToMarkdown(html, { inline = false } = {}) {
    const doc = new DOMParser().parseFromString(String(html ?? ''), 'text/html');
    const lines = [];
    let line = '';
    let look = null; // the colour, bold and italic of the block the current line is in
    const flush = () => {
        let clean = line.replace(/[ \t]+\n/g, '\n').replace(/\n[ \t]+/g, '\n').trim();
        if (clean && look) {
            if (look.italic) clean = around(clean, '*', '*');
            if (look.bold) clean = around(clean, '**', '**');
            clean = highlight(paint(clean, look.color), look.mark);
        }
        if (clean) lines.push(clean);
        line = '';
        look = null;
    };
    const gap = () => {
        flush();
        if (lines.length && lines[lines.length - 1] !== '') lines.push('');
    };
    const add = (text, here) => {
        if (!line && !text.trim()) return;
        if (!line) look = here;
        line += text;
    };
    /** A whole element on its own line (a heading, a list item, a table row), in the colour around it. */
    const own = (node, here, inHeading = false) => {
        const mine = looks(node);
        const inside = within(mine, here);
        let words = [...node.childNodes].map((child) => inlineOf(child, inside, inHeading)).join('').replace(/\s+/g, ' ').trim();
        if (mine.italic && words) words = around(words, '*', '*');
        if (mine.bold && !inHeading && words) words = around(words, '**', '**');
        return highlight(paint(words, inside.color), inside.mark);
    };
    const walk = (node, here = NONE, list = null) => {
        if (node.nodeType === 3) {
            add(inlineOf(node, here), { ...here });
            return;
        }
        if (node.nodeType !== 1 || SKIP.has(node.tagName)) return;
        const tag = node.tagName;
        if (!BLOCK.has(tag)) {
            add(inlineOf(node, here), { ...here });
            return;
        }
        const heading = tag.match(/^H([1-6])$/);
        if (heading) {
            gap();
            const words = own(node, here, true);
            if (words) lines.push(`${'#'.repeat(Math.min(Number(heading[1]), 3))} ${words}`);
            gap();
            return;
        }
        const mine = looks(node);
        const color = within(mine, here);
        if (tag === 'UL' || tag === 'OL') {
            flush();
            let n = 0;
            for (const child of node.children) {
                if (child.tagName !== 'LI') {
                    walk(child, color, tag);
                    continue;
                }
                n += 1;
                const nested = [...child.children].filter((one) => one.tagName === 'UL' || one.tagName === 'OL');
                const shell = child.cloneNode(true);
                for (const one of [...shell.children]) if (one.tagName === 'UL' || one.tagName === 'OL') one.remove();
                const words = own(shell, color);
                if (words) lines.push(`${tag === 'OL' ? `${n}.` : '-'} ${words}`);
                const itemLook = looks(child);
                for (const one of nested) walk(one, within(itemLook, color), tag);
            }
            if (!list) gap();
            return;
        }
        if (tag === 'TR') {
            flush();
            const cells = [...node.children].map((cell) => own(cell, color)).filter(Boolean);
            if (cells.length) lines.push(cells.join(' · '));
            return;
        }
        if (tag === 'HR') {
            gap();
            return;
        }
        const paragraph = tag === 'P' || tag === 'BLOCKQUOTE' || tag === 'PRE';
        if (paragraph) gap();
        else flush();
        for (const child of node.childNodes) {
            const before = line;
            walk(child, color, list);
            // Bold or italic set on the block itself: its own line carries them.
            if ((mine.bold || mine.italic) && !before && line && look) look = { ...look, bold: mine.bold, italic: mine.italic };
        }
        if (paragraph) gap();
        else flush();
    };
    walk(doc.body);
    flush();
    let text = lines.join('\n').replace(/\n{3,}/g, '\n\n').trim();
    if (inline) text = text.split('\n').map((one) => one.replace(/^(#{1,3}|-|\d{1,3}\.)\s+/, '')).filter(Boolean).join(' ');
    return text;
}
