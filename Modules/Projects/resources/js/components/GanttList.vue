<script setup>
import { computed } from 'vue';
import { AlertTriangle, ArrowRight } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { byDate, span } from '../gantt';
import { taskTone } from '../lib';

/**
 * The Gantt on a phone (PJ-8): the same tasks as a date-ordered list,
 * each with its days and the tasks it starts after; a red note when it
 * starts before one of them ends. A tap opens the task (its days change
 * in the task form there).
 */
const props = defineProps({
    tasks: { type: Array, required: true },
    links: { type: Array, required: true },
});
const emit = defineEmits(['open']);

const names = computed(() => Object.fromEntries(props.tasks.map((task) => [task.id, task.title])));
const rows = computed(() => byDate(props.tasks).filter((task) => span(task)).map((task) => {
    const before = props.links.filter((link) => link.to_task_id === task.id);
    return { task, bar: span(task), after: before.map((link) => names.value[link.from_task_id]).filter(Boolean), clash: before.some((link) => link.clash) };
}));
</script>

<template>
    <ol class="space-y-2">
        <li v-for="row in rows" :key="row.task.id">
            <button type="button" class="card block w-full px-4 py-3 text-start" @click="emit('open', row.task.id)">
                <span class="flex items-start justify-between gap-2">
                    <span class="text-[13.5px] font-medium" :class="row.task.status === 'done' ? 'text-muted line-through' : ''">{{ row.task.title }}</span>
                    <AppBadge :tone="taskTone(row.task.status)">{{ t(`projects.task_statuses.${row.task.status}`) }}</AppBadge>
                </span>
                <span class="mt-1 flex items-center gap-1.5 text-[12.5px]" :class="row.task.overdue ? 'font-medium text-bad' : 'text-muted'">
                    {{ formatDate(row.bar.begin) }}
                    <template v-if="row.bar.end !== row.bar.begin"><ArrowRight class="size-3 rtl:rotate-180" aria-hidden="true" />{{ formatDate(row.bar.end) }}</template>
                    <span v-if="row.task.overdue">· {{ t('projects.gantt.late') }}</span>
                </span>
                <span v-if="row.after.length" class="mt-1 block text-[12px] text-fg-2">{{ t('projects.gantt.after_list', { names: row.after.join(', ') }) }}</span>
                <span v-if="row.clash" class="mt-1 flex items-center gap-1 text-[12px] text-bad"><AlertTriangle class="size-3.5" aria-hidden="true" />{{ t('projects.gantt.clash') }}</span>
            </button>
        </li>
    </ol>
</template>
