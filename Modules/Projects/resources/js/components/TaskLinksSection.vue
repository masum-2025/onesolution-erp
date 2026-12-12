<script setup>
import { computed, ref, watch } from 'vue';
import { AlertTriangle, Link2, X } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { reaches } from '../gantt';

/**
 * In the task panel (PJ-8): the tasks this one starts after, and those
 * that wait for it. Who runs the project adds one from a list (tasks that
 * would make a circle are left out; the server checks again) or removes
 * one, with undo. Works on a phone too, where the chart is a list.
 */
const props = defineProps({
    task: { type: Object, required: true },
    projectId: { type: String, required: true },
    calls: { type: Object, required: true },
});
const emit = defineEmits(['linked']);

const tasks = ref([]);
const links = ref([]);
const canPlan = ref(false);
const state = ref('loading');
const choice = ref('');
const busy = ref(false);

async function load() {
    try {
        const answer = await props.calls.gantt(props.projectId);
        tasks.value = answer.data.tasks;
        links.value = answer.data.links;
        canPlan.value = answer.meta.can.plan;
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}
watch(() => props.task.id, () => { choice.value = ''; load(); }, { immediate: true });

const names = computed(() => Object.fromEntries(tasks.value.map((one) => [one.id, one.title])));
const before = computed(() => links.value.filter((link) => link.to_task_id === props.task.id));
const after = computed(() => links.value.filter((link) => link.from_task_id === props.task.id));
// Not itself, not one already before it, not one that already waits for it (a circle).
const choices = computed(() => tasks.value.filter((one) => one.id !== props.task.id
    && !before.value.some((link) => link.from_task_id === one.id)
    && !reaches(links.value, props.task.id, one.id)));

async function add(fromId = choice.value) {
    if (!fromId) return;
    busy.value = true;
    try {
        await props.calls.addLink(props.projectId, fromId, props.task.id);
        choice.value = '';
        await load();
        emit('linked');
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
async function remove(link) {
    busy.value = true;
    try {
        await props.calls.removeLink(props.projectId, link.id);
        toast.success(t('projects.gantt.unlinked'), { action: { label: t('projects.team.undo'), run: () => add(link.from_task_id) } });
        await load();
        emit('linked');
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section :aria-label="t('projects.gantt.links_title')">
        <h3 class="mb-2 flex items-center gap-1.5 text-[13px] font-semibold text-fg-2"><Link2 class="size-3.5" aria-hidden="true" />{{ t('projects.gantt.links_title') }}</h3>
        <p v-if="state === 'loading'" class="text-[13px] text-muted">{{ t('projects.gantt.loading') }}</p>
        <p v-else-if="state === 'error'" class="text-[13px] text-bad">
            {{ t('projects.gantt.error') }} <button type="button" class="ms-1 underline" @click="load">{{ t('projects.team.retry') }}</button>
        </p>
        <template v-else>
            <p class="mb-1 text-[12.5px] text-muted">{{ t('projects.gantt.starts_after') }}</p>
            <p v-if="!before.length" class="mb-2 text-[13px] text-faint">{{ t('projects.gantt.after_none') }}</p>
            <ul v-else class="mb-2 flex flex-wrap gap-2">
                <li v-for="link in before" :key="link.id" class="flex items-center gap-1 rounded-full border py-1 ps-3 pe-1 text-[13px]" :class="link.clash ? 'border-bad' : 'border-line'">
                    <AlertTriangle v-if="link.clash" class="size-3.5 text-bad" :aria-label="t('projects.gantt.clash')" />
                    {{ names[link.from_task_id] ?? '—' }}
                    <button v-if="canPlan" type="button" class="grid size-6 place-items-center rounded-full hover:bg-subtle" :disabled="busy" :aria-label="t('projects.gantt.unlink', { name: names[link.from_task_id] ?? '' })" @click="remove(link)">
                        <X class="size-3.5" aria-hidden="true" />
                    </button>
                </li>
            </ul>
            <p v-if="before.some((link) => link.clash)" class="mb-2 text-[12.5px] text-bad">{{ t('projects.gantt.clash') }}</p>
            <form v-if="canPlan && choices.length" class="mb-3 flex gap-2" @submit.prevent="add()">
                <select v-model="choice" class="field-input min-w-0 flex-1" :aria-label="t('projects.gantt.choose_before')">
                    <option value="" disabled>{{ t('projects.gantt.choose_before') }}</option>
                    <option v-for="one in choices" :key="one.id" :value="one.id">{{ one.title }}</option>
                </select>
                <AppButton type="submit" size="sm" variant="secondary" :loading="busy" :disabled="!choice">{{ t('projects.gantt.link') }}</AppButton>
            </form>
            <p v-if="after.length" class="text-[12.5px] text-muted">{{ t('projects.gantt.waits_list', { names: after.map((link) => names[link.to_task_id]).filter(Boolean).join(', ') }) }}</p>
        </template>
    </section>
</template>
