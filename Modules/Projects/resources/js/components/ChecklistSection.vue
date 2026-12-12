<script setup>
import { computed, ref, watch } from 'vue';
import { ArrowDown, ArrowUp, Check, Plus, Trash2 } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import { RichText, RichTextInput } from '@/ui';
import { plainText } from '@/lib/markdown';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * A task's checklist (PJ-1): its small steps, ticked off by the task's
 * people or a manager (can.move). Each change carries the item's version;
 * a change someone else made meanwhile reloads the list. Removing offers
 * Undo (the item comes back in its place). Emits the task with its new
 * "done/total" after every change.
 */
const props = defineProps({
    task: { type: Object, required: true },
    projectId: { type: String, required: true },
    calls: { type: Object, required: true },
});
const emit = defineEmits(['task']);

const items = ref([]);
const state = ref('loading'); // loading | ready | error
const title = ref('');
const busy = ref(false);
const editing = ref(null); // { id, title }
const canChange = computed(() => props.task.can.move);
const done = computed(() => items.value.filter((item) => item.done).length);

async function load() {
    state.value = 'loading';
    try {
        items.value = (await props.calls.items(props.projectId, props.task.id)).data;
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}
watch(() => props.task.id, () => {
    title.value = '';
    editing.value = null;
    load();
}, { immediate: true });

// One change at a time; a version conflict reloads what is there now.
async function run(call) {
    if (busy.value) return null;
    busy.value = true;
    try {
        const result = await call();
        if (result?.task) emit('task', result.task);
        return result;
    } catch (error) {
        toast.error(error.message);
        if (error.code === 'version_conflict' || error.code === 'item_not_found') await load();
        return null;
    } finally {
        busy.value = false;
    }
}

async function add() {
    const text = title.value.trim();
    if (!text) return;
    const result = await run(() => props.calls.addItem(props.projectId, props.task.id, { title: text }));
    if (result) {
        items.value = [...items.value, result.data];
        title.value = '';
    }
}

function replace(item) {
    items.value = items.value.map((row) => (row.id === item.id ? item : row));
}

async function tick(item) {
    const result = await run(() => props.calls.changeItem(props.projectId, props.task.id, item.id, { done: !item.done, base_version: item.version }));
    if (result) replace(result.data);
}

async function rename() {
    const { id, title: text } = editing.value ?? {};
    const item = items.value.find((row) => row.id === id);
    editing.value = null;
    if (!item || !text?.trim() || text.trim() === item.title) return;
    const result = await run(() => props.calls.changeItem(props.projectId, props.task.id, id, { title: text.trim(), base_version: item.version }));
    if (result) replace(result.data);
}

async function move(index, by) {
    const order = items.value.map((item) => item.id);
    const [id] = order.splice(index, 1);
    order.splice(index + by, 0, id);
    const result = await run(() => props.calls.orderItems(props.projectId, props.task.id, order));
    if (result) items.value = result.data.map((itemId) => items.value.find((item) => item.id === itemId)).filter(Boolean);
}

async function remove(item) {
    const before = items.value.map((row) => row.id);
    const result = await run(() => props.calls.removeItem(props.projectId, props.task.id, item.id, item.version));
    if (!result) return;
    items.value = items.value.filter((row) => row.id !== item.id);
    toast.success(t('projects.checklist.removed', { title: item.title }), {
        action: { label: t('projects.checklist.undo'), run: () => restore(item, before) },
    });
}

// Undo: the item again, ticked as it was, in its old place.
async function restore(item, before) {
    let made = await run(() => props.calls.addItem(props.projectId, props.task.id, { title: item.title }));
    if (!made) return;
    if (item.done) made = (await run(() => props.calls.changeItem(props.projectId, props.task.id, made.data.id, { done: true, base_version: made.data.version }))) ?? made;
    const order = before.map((id) => (id === item.id ? made.data.id : id)).filter((id) => id === made.data.id || items.value.some((row) => row.id === id));
    await run(() => props.calls.orderItems(props.projectId, props.task.id, order));
    await load();
}
</script>

<template>
    <section :aria-label="t('projects.checklist.title')">
        <div class="mb-2 flex items-center justify-between gap-2">
            <h3 class="text-[13px] font-semibold text-fg-2">{{ t('projects.checklist.title') }}</h3>
            <span v-if="items.length" class="text-[12px] text-muted">{{ t('projects.checklist.count', { done, total: items.length }) }}</span>
        </div>
        <div v-if="items.length" class="mb-2 h-1.5 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="done" aria-valuemin="0" :aria-valuemax="items.length" :aria-label="t('projects.checklist.title')">
            <div class="h-full rounded-full bg-ok transition-all" :style="{ inlineSize: `${(done / items.length) * 100}%` }"></div>
        </div>

        <p v-if="state === 'loading'" class="text-[13px] text-muted">{{ t('projects.checklist.loading') }}</p>
        <p v-else-if="state === 'error'" class="text-[13px] text-bad">
            {{ t('projects.checklist.error') }}
            <button type="button" class="ms-1 underline" @click="load">{{ t('projects.checklist.retry') }}</button>
        </p>
        <p v-else-if="!items.length" class="text-[13px] text-muted">{{ t(canChange ? 'projects.checklist.none' : 'projects.checklist.none_read') }}</p>
        <ul v-else class="divide-y divide-line rounded-lg border border-line">
            <li v-for="(item, index) in items" :key="item.id" class="group flex items-center gap-2 px-2.5 py-1.5">
                <button type="button" class="grid size-5 shrink-0 place-items-center rounded border transition"
                    :class="item.done ? 'border-ok bg-ok text-white' : 'border-line-strong bg-raised'"
                    :disabled="!canChange || busy" role="checkbox" :aria-checked="item.done" :aria-label="plainText(item.title)" @click="tick(item)">
                    <Check v-if="item.done" class="size-3.5" aria-hidden="true" />
                </button>
                <RichTextInput v-if="editing?.id === item.id" v-model="editing.title" inline class="py-1 text-[13px]" maxlength="200"
                    :aria-label="t('projects.checklist.rename')" @keydown.enter.prevent="rename" @keydown.esc="editing = null" @blur="rename" />
                <span v-else class="min-w-0 flex-1 text-[13px]" :class="item.done ? 'text-muted line-through' : 'text-fg'"
                    @click="canChange && (editing = { id: item.id, title: item.title })">
                    <RichText :text="item.title" inline />
                    <span v-if="item.done && item.done_by" class="block text-[11.5px] no-underline text-muted">{{ t('projects.checklist.ticked_by', { name: item.done_by }) }}</span>
                </span>
                <span v-if="canChange" class="flex shrink-0 items-center opacity-100 sm:opacity-0 sm:group-focus-within:opacity-100 sm:group-hover:opacity-100">
                    <AppButton size="icon" variant="ghost" :icon="ArrowUp" :disabled="index === 0 || busy" :aria-label="t('projects.checklist.up')" @click="move(index, -1)" />
                    <AppButton size="icon" variant="ghost" :icon="ArrowDown" :disabled="index === items.length - 1 || busy" :aria-label="t('projects.checklist.down')" @click="move(index, 1)" />
                    <AppButton size="icon" variant="ghost" :icon="Trash2" :disabled="busy" :aria-label="t('projects.checklist.remove')" @click="remove(item)" />
                </span>
            </li>
        </ul>

        <form v-if="canChange && state === 'ready'" class="mt-2 flex items-center gap-2" @submit.prevent="add">
            <label class="sr-only" for="checklist-new">{{ t('projects.checklist.add') }}</label>
            <RichTextInput id="checklist-new" v-model="title" inline maxlength="200" :placeholder="t('projects.checklist.placeholder')" />
            <AppButton type="submit" size="icon" variant="primary" :icon="Plus" :loading="busy" :disabled="!title.trim()" :aria-label="t('projects.checklist.add')" />
        </form>
        <p v-if="canChange && items.length" class="mt-1 text-[11.5px] text-muted">{{ t('projects.checklist.hint') }}</p>
    </section>
</template>
