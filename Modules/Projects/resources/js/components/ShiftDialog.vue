<script setup>
import { ArrowRight } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';

/**
 * Asked before a move on the chart pushes later tasks (PJ-8): which ones
 * move and by how many days. "Move them too", "Only this task" or cancel:
 * nothing moves silently.
 */
defineProps({
    open: Boolean,
    task: { type: Object, default: null },
    moves: { type: Array, default: () => [] },
    busy: Boolean,
});
const emit = defineEmits(['close', 'all', 'only']);
</script>

<template>
    <AppDialog :open="open" :title="t('projects.gantt.shift_title')" @close="emit('close')">
        <p class="mb-3 text-[13.5px]">{{ t('projects.gantt.shift_text', { task: task?.title ?? '', count: formatNumber(moves.length) }) }}</p>
        <ul class="max-h-72 space-y-1.5 overflow-y-auto">
            <li v-for="move in moves" :key="move.id" class="rounded-lg bg-subtle px-3 py-2 text-[13px]">
                <p class="font-medium">{{ move.title }}</p>
                <p class="flex flex-wrap items-center gap-1 text-[12.5px] text-muted">
                    {{ formatDate(move.starts_on ?? move.due_on) }}<ArrowRight class="size-3 rtl:rotate-180" aria-hidden="true" />
                    <span class="text-fg">{{ formatDate(move.new_starts_on ?? move.new_due_on) }}</span>
                    · {{ t('projects.gantt.days_later', { count: formatNumber(move.days) }) }}
                </p>
            </li>
        </ul>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('projects.common.cancel') }}</AppButton>
            <AppButton variant="secondary" :disabled="busy" @click="emit('only')">{{ t('projects.gantt.only_this') }}</AppButton>
            <AppButton variant="primary" :loading="busy" @click="emit('all')">{{ t('projects.gantt.move_all') }}</AppButton>
        </template>
    </AppDialog>
</template>
