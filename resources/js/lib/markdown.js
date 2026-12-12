/**
 * The small, safe text formatting of the shared editor (RichTextInput) and
 * its reader (RichText). Text is stored as plain text with a few marks, so
 * old text, exports, print and offline copies stay plain:
 *
 *   **bold**   *italic* or _italic_   [words](https://…)   https://… on its own
 *   # / ## / ### heading     - or * bullet     1. numbered     blank line: new paragraph
 *
 * parse() gives a small tree that RichText turns into Vue elements: never
 * HTML strings, so nothing typed can run as code. Links open only http,
 * https and mailto addresses. "inline" text (a checklist item) keeps only
 * bold, italic and links on one line.
 */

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

        if (ch === '\\' && i + 1 < text.length && '\\*_[]()#-'.includes(text[i + 1])) {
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
