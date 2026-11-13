<script setup>
import { computed } from 'vue';
import { CalendarX2, UserX } from 'lucide-vue-next';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { t } from '@/lib/i18n';
import { rowsFromSlots } from '../lib';
import WeekGrid from './WeekGrid.vue';

/**
 * A week across sections (a teacher's or a room's) from a useResource():
 * loading, error, "not found" and "no classes" states and the grid by time.
 */
const props = defineProps({
    resource: { type: Object, required: true },
    notFoundTitle: { type: String, default: '' },
    notFoundText: { type: String, default: '' },
    emptyText: { type: String, default: '' },
    showTeacher: { type: Boolean, default: true },
});

const week = computed(() => props.resource.data.value?.data ?? null);
const names = computed(() => props.resource.data.value?.meta ?? {});
const rows = computed(() => rowsFromSlots(week.value?.slots));
const error = computed(() => props.resource.error.value);
</script>

<template>
    <SkeletonRows v-if="resource.loading.value && !week" :rows="5" />
    <section v-else-if="error?.status === 404" class="card">
        <EmptyState :icon="UserX" :title="notFoundTitle || t('timetable.week.not_found')" :text="notFoundText || error.message" />
    </section>
    <ErrorState v-else-if="error && !week" :error="error" @retry="resource.reload()" />
    <section v-else-if="week && !week.slots.length" class="card">
        <EmptyState :icon="CalendarX2" :title="t('timetable.week.empty_title')" :text="emptyText || t('timetable.week.empty_text')" />
    </section>
    <WeekGrid v-else-if="week" :days="week.days" :rows="rows" :slots="week.slots" :names="names" by="time" :today="week.today" show-section :show-teacher="showTeacher" />
</template>
