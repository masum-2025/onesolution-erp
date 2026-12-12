<script>
import { h } from 'vue';
import { parse } from '@/lib/markdown';

/**
 * Shows text written with the shared editor (RichTextInput): bold,
 * italic, colours, highlights, links, headings and lists. Built from Vue elements, never from
 * HTML strings, so typed text cannot run as code. Links open in a new tab
 * without passing on the page. `inline`: one line, for a checklist item.
 *
 *   <RichText :text="project.description" />
 *   <RichText :text="item.title" inline />
 */
// Readable in light and dark themes (the classes are written out so the CSS build keeps them).
export const COLOR_CLASSES = {
    red: 'text-red-700 dark:text-red-400',
    orange: 'text-orange-700 dark:text-orange-400',
    green: 'text-green-700 dark:text-green-400',
    blue: 'text-blue-700 dark:text-blue-400',
    purple: 'text-purple-700 dark:text-purple-400',
    gray: 'text-gray-500 dark:text-gray-400',
};
// Highlights behind words: light enough to read dark text on, soft in the dark theme.
export const MARK_CLASSES = {
    yellow: 'bg-yellow-200 dark:bg-yellow-400/30',
    green: 'bg-green-200 dark:bg-green-400/30',
    blue: 'bg-sky-200 dark:bg-sky-400/30',
    pink: 'bg-pink-200 dark:bg-pink-400/30',
    orange: 'bg-orange-200 dark:bg-orange-400/30',
};
const HEADINGS = { 1: 'text-[15px] font-semibold', 2: 'text-[14px] font-semibold', 3: 'text-[13.5px] font-semibold' };

function inline(nodes) {
    return nodes.map((node) => {
        if (node.type === 'text') return node.text;
        if (node.type === 'br') return h('br');
        if (node.type === 'strong') return h('strong', { class: 'font-semibold' }, inline(node.children));
        if (node.type === 'em') return h('em', inline(node.children));
        if (node.type === 'color') return h('span', { class: COLOR_CLASSES[node.color] }, inline(node.children));
        if (node.type === 'mark') return h('mark', { class: `rounded-sm px-0.5 text-inherit ${MARK_CLASSES[node.color]}` }, inline(node.children));
        return h('a', { href: node.href, target: '_blank', rel: 'noopener noreferrer nofollow', class: 'text-brand-text underline underline-offset-2 break-words', onClick: (event) => event.stopPropagation() }, inline(node.children));
    });
}

export default {
    name: 'RichText',
    props: {
        text: { type: String, default: '' },
        inline: Boolean,
        tag: { type: String, default: null },
    },
    setup(props) {
        return () => {
            const blocks = parse(props.text, { inline: props.inline });
            if (props.inline) return h(props.tag ?? 'span', { dir: 'auto' }, blocks.length ? inline(blocks[0].children) : []);
            return h(props.tag ?? 'div', { class: 'space-y-2 break-words', dir: 'auto' }, blocks.map((block) => {
                if (block.type === 'h') return h('p', { class: HEADINGS[block.level], role: 'heading', 'aria-level': block.level + 3 }, inline(block.children));
                if (block.type === 'ul' || block.type === 'ol') {
                    return h(block.type, { class: block.type === 'ul' ? 'list-disc space-y-0.5 ps-5' : 'list-decimal space-y-0.5 ps-5' }, block.items.map((item) => h('li', inline(item))));
                }
                return h('p', inline(block.children));
            }));
        };
    },
};
</script>
