<script setup>
import { computed, nextTick, ref } from 'vue';
import { Bold, Eye, Heading, Highlighter, Italic, Link, List, ListOrdered, Palette, PenLine } from 'lucide-vue-next';
import { t } from '@/lib/i18n';
import { COLORS, MARKS, htmlToMarkdown, looksLikeAddress } from '@/lib/markdown';
import RichText, { COLOR_CLASSES, MARK_CLASSES } from './RichText.vue';

defineOptions({ inheritAttrs: false });

/**
 * The shared text editor: a plain text field with a small toolbar (bold,
 * italic, link; in longer text also heading, bullet and numbered lists)
 * and a preview. It writes the few marks of lib/markdown.js, so what is
 * stored stays plain text; RichText shows it. No library, no HTML.
 *
 *   <RichTextInput :id="id" v-model="form.description" maxlength="5000" />
 *   <RichTextInput v-model="title" inline maxlength="200" @keydown.enter.prevent="save" />
 *
 * Attributes (id, aria-*, maxlength, events such as @keydown and @blur)
 * go to the field itself. Toolbar buttons keep the field's focus, so a
 * field that saves on blur is not saved by pressing them. Keys: Ctrl/⌘ + B,
 * I or K. A colour (one of COLORS) or a highlight behind them (one of MARKS)
 * goes round the chosen words.
 *
 * Pasting keeps what was copied: links, bold, italic, headings, lists and
 * colours (htmlToMarkdown; colours to the nearest of COLORS). An address
 * pasted over chosen words makes them a link. Ctrl/⌘ + Shift + V pastes
 * the words only.
 */
const props = defineProps({
    modelValue: { type: String, default: '' },
    inline: Boolean,
    rows: { type: [Number, String], default: 4 },
    maxlength: { type: [Number, String], default: null },
});
const emit = defineEmits(['update:modelValue']);

const field = ref(null);
const previewing = ref(false);
const limit = computed(() => (props.maxlength ? Number(props.maxlength) : Infinity));

// The open colour picker: 'color' (the words) or 'mark' (a highlight behind them).
const picking = ref(null);
const swatches = computed(() => (picking.value === 'mark'
    ? MARKS.map((name) => ({ name, mark: `mark-${name}`, classes: `${MARK_CLASSES[name]} text-fg`, label: `core.rich_text.marks.${name}` }))
    : COLORS.map((name) => ({ name, mark: name, classes: `${COLOR_CLASSES[name]} font-bold`, label: `core.rich_text.colors.${name}` }))));
let plainPaste = false;

function put(value, from, to) {
    if (value.length > limit.value) return;
    emit('update:modelValue', value);
    nextTick(() => {
        field.value?.focus();
        field.value?.setSelectionRange(from, to);
    });
}

/** Marks around the chosen words (or around a placeholder word, chosen for typing over). */
function wrap(before, after, placeholder) {
    const el = field.value;
    if (!el) return;
    const value = props.modelValue ?? '';
    const start = el.selectionStart ?? value.length;
    const end = el.selectionEnd ?? value.length;
    const picked = value.slice(start, end) || placeholder;
    put(value.slice(0, start) + before + picked + after + value.slice(end), start + before.length, start + before.length + picked.length);
}

function link() {
    const el = field.value;
    if (!el) return;
    const value = props.modelValue ?? '';
    const start = el.selectionStart ?? value.length;
    const end = el.selectionEnd ?? value.length;
    const picked = value.slice(start, end);
    // Chosen words that are an address already: the link is ready, its words chosen to be renamed.
    if (picked && looksLikeAddress(picked)) {
        const inserted = `[${picked}](${picked.trim()})`;
        return put(value.slice(0, start) + inserted + value.slice(end), start + 1, start + 1 + picked.length);
    }
    const words = picked || t('core.rich_text.link_words');
    const inserted = `[${words}](https://)`;
    // The address is chosen, ready to be typed or pasted ("google.com" alone works too).
    const at = start + words.length + 3;
    put(value.slice(0, start) + inserted + value.slice(end), at, at + 8);
}

/** Every chosen line starts with the mark (or loses it when all have it). */
function lines(kind) {
    const el = field.value;
    if (!el) return;
    const value = props.modelValue ?? '';
    const from = value.lastIndexOf('\n', (el.selectionStart ?? 0) - 1) + 1;
    let to = value.indexOf('\n', el.selectionEnd ?? value.length);
    if (to === -1) to = value.length;
    const picked = value.slice(from, to).split('\n');
    const marks = { heading: /^#{1,3}\s+/, bullets: /^\s*[-*•]\s+/, numbers: /^\s*\d{1,3}[.)]\s+/ };
    const all = picked.every((line) => marks[kind].test(line));
    const changed = picked.map((line, index) => {
        const bare = line.replace(marks.heading, '').replace(marks.bullets, '').replace(marks.numbers, '');
        if (all) return bare;
        return { heading: `## ${bare}`, bullets: `- ${bare}`, numbers: `${index + 1}. ${bare}` }[kind];
    }).join('\n');
    put(value.slice(0, from) + changed + value.slice(to), from, from + changed.length);
}

/** The chosen words in a colour or highlight; "none" takes those marks (of the open picker) out of them. */
function color(mark) {
    const kind = picking.value;
    picking.value = null;
    if (mark !== 'none') return wrap(`{${mark}}`, `{/${mark}}`, t('core.rich_text.colored_words'));
    const el = field.value;
    if (!el) return;
    const value = props.modelValue ?? '';
    const start = el.selectionStart ?? 0;
    const end = el.selectionEnd ?? value.length;
    const names = kind === 'mark' ? MARKS.map((name) => `mark-${name}`) : COLORS;
    const bare = value.slice(start, end).replace(new RegExp(`\\{/?(${names.join('|')})\\}`, 'g'), '');
    put(value.slice(0, start) + bare + value.slice(end), start, start + bare.length);
}

/** Text at the cursor (in place of the chosen words), cut to the field's limit. */
function insert(text) {
    const el = field.value;
    const value = props.modelValue ?? '';
    const start = el?.selectionStart ?? value.length;
    const end = el?.selectionEnd ?? value.length;
    const room = limit.value - (value.length - (end - start));
    const fitted = text.slice(0, Math.max(0, room));
    put(value.slice(0, start) + fitted + value.slice(end), start + fitted.length, start + fitted.length);
}

function paste(event) {
    const data = event.clipboardData;
    if (!data || plainPaste) {
        plainPaste = false;
        return;
    }
    const el = field.value;
    const value = props.modelValue ?? '';
    const picked = el ? value.slice(el.selectionStart, el.selectionEnd) : '';
    const plain = data.getData('text/plain');
    // An address pasted over chosen words: they become its link.
    if (picked.trim() && looksLikeAddress(plain)) {
        event.preventDefault();
        return insert(`[${picked}](${plain.trim()})`);
    }
    const html = data.getData('text/html');
    if (!html) return;
    const text = htmlToMarkdown(html, { inline: props.inline });
    if (!text) return;
    event.preventDefault();
    insert(text);
}

function keys(event) {
    if ((event.ctrlKey || event.metaKey) && event.shiftKey && event.key.toLowerCase() === 'v') {
        plainPaste = true;
        return;
    }
    if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
    const key = event.key.toLowerCase();
    if (key === 'b') { event.preventDefault(); wrap('**', '**', t('core.rich_text.bold')); }
    if (key === 'i') { event.preventDefault(); wrap('*', '*', t('core.rich_text.italic')); }
    if (key === 'k') { event.preventDefault(); link(); }
}

const tools = computed(() => [
    { key: 'bold', icon: Bold, run: () => wrap('**', '**', t('core.rich_text.bold')) },
    { key: 'italic', icon: Italic, run: () => wrap('*', '*', t('core.rich_text.italic')) },
    { key: 'link', icon: Link, run: link },
    { key: 'color', icon: Palette, run: () => { picking.value = picking.value === 'color' ? null : 'color'; } },
    { key: 'mark', icon: Highlighter, run: () => { picking.value = picking.value === 'mark' ? null : 'mark'; } },
    ...(props.inline ? [] : [
        { key: 'heading', icon: Heading, run: () => lines('heading') },
        { key: 'bullets', icon: List, run: () => lines('bullets') },
        { key: 'numbers', icon: ListOrdered, run: () => lines('numbers') },
    ]),
]);
</script>

<template>
    <!-- One line (a checklist item): the buttons show while the field is in use. -->
    <div v-if="inline" class="group/rt flex min-w-0 flex-1 items-center gap-1">
        <input ref="field" v-bind="$attrs" :value="modelValue" :maxlength="maxlength" class="field-input min-w-0 flex-1"
            @input="emit('update:modelValue', $event.target.value)" @keydown="keys" @paste="paste" />
        <span class="hidden shrink-0 items-center group-focus-within/rt:flex" role="toolbar" :aria-label="t('core.rich_text.toolbar')">
            <button v-for="tool in tools" :key="tool.key" type="button" tabindex="-1" class="grid size-7 place-items-center rounded-md text-muted hover:bg-subtle hover:text-fg"
                :title="t(`core.rich_text.${tool.key}`)" :aria-label="t(`core.rich_text.${tool.key}`)" @mousedown.prevent @click="tool.run">
                <component :is="tool.icon" class="size-3.5" aria-hidden="true" />
            </button>
            <span v-if="picking" class="flex items-center gap-1 rounded-md border border-line bg-raised px-1 py-0.5" role="group" :aria-label="t(`core.rich_text.${picking}`)">
                <button v-for="swatch in swatches" :key="swatch.mark" type="button" class="grid size-6 place-items-center rounded" :class="swatch.classes"
                    :title="t(swatch.label)" :aria-label="t(swatch.label)" @mousedown.prevent @click="color(swatch.mark)">A</button>
                <button type="button" class="grid size-6 place-items-center rounded text-[11px] text-muted line-through" :title="t(`core.rich_text.${picking === 'mark' ? 'marks' : 'colors'}.none`)"
                    :aria-label="t(`core.rich_text.${picking === 'mark' ? 'marks' : 'colors'}.none`)" @mousedown.prevent @click="color('none')">A</button>
            </span>
        </span>
    </div>

    <div v-else class="min-w-0 flex-1">
        <div class="mb-1 flex flex-wrap items-center gap-0.5" role="toolbar" :aria-label="t('core.rich_text.toolbar')">
            <template v-if="!previewing">
                <button v-for="tool in tools" :key="tool.key" type="button" class="grid size-8 place-items-center rounded-md text-muted hover:bg-subtle hover:text-fg"
                    :title="t(`core.rich_text.${tool.key}`)" :aria-label="t(`core.rich_text.${tool.key}`)" @mousedown.prevent @click="tool.run">
                    <component :is="tool.icon" class="size-4" aria-hidden="true" />
                </button>
                <span v-if="picking" class="flex items-center gap-1 rounded-md border border-line bg-raised px-1 py-0.5" role="group" :aria-label="t(`core.rich_text.${picking}`)">
                <button v-for="swatch in swatches" :key="swatch.mark" type="button" class="grid size-6 place-items-center rounded" :class="swatch.classes"
                    :title="t(swatch.label)" :aria-label="t(swatch.label)" @mousedown.prevent @click="color(swatch.mark)">A</button>
                <button type="button" class="grid size-6 place-items-center rounded text-[11px] text-muted line-through" :title="t(`core.rich_text.${picking === 'mark' ? 'marks' : 'colors'}.none`)"
                    :aria-label="t(`core.rich_text.${picking === 'mark' ? 'marks' : 'colors'}.none`)" @mousedown.prevent @click="color('none')">A</button>
            </span>
            </template>
            <button type="button" class="ms-auto inline-flex items-center gap-1 rounded-md px-2 py-1 text-[12px] text-muted hover:bg-subtle hover:text-fg" :aria-pressed="previewing" @click="previewing = !previewing">
                <component :is="previewing ? PenLine : Eye" class="size-3.5" aria-hidden="true" />{{ t(previewing ? 'core.rich_text.write' : 'core.rich_text.preview') }}
            </button>
        </div>
        <div v-if="previewing" class="field-input min-h-[5rem] text-[13.5px]">
            <RichText v-if="modelValue?.trim()" :text="modelValue" />
            <p v-else class="text-muted">{{ t('core.rich_text.nothing') }}</p>
        </div>
        <textarea v-else ref="field" v-bind="$attrs" :value="modelValue" :rows="rows" :maxlength="maxlength" class="field-input w-full"
            @input="emit('update:modelValue', $event.target.value)" @keydown="keys" @paste="paste"></textarea>
    </div>
</template>
