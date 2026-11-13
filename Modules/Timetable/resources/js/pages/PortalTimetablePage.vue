<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { CalendarClock, UserX } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { portalTimetableApi } from '../api';
import { rangeText, rowsFromPeriods, slotsIn } from '../lib';
import WeekGrid from '../components/WeekGrid.vue';

/**
 * A student's routine in the client's portal (or a child's, from the child's
 * record): today's classes first, then the week. Read only; only the published
 * routine of the section the student is in now. Not published yet is an empty
 * state, not an error.
 */
const route = useRoute();
const view = useResource(() => portalTimetableApi.show(route.params.record || null));
const data = computed(() => view.data.value?.data ?? null);
const names = computed(() => view.data.value?.meta ?? {});
const rows = computed(() => rowsFromPeriods(data.value?.bells?.periods));
const days = computed(() => data.value?.days ?? []);
const number = (value) => formatNumber(value);
const todayRows = computed(() => rows.value.filter((row) => !row.is_break).map((row) => ({ row, slots: slotsIn(data.value?.slots, data.value?.today, row) })).filter((item) => item.slots.length));
const nameOf = (id) => textIn(names.value.subjects?.[id]?.name);
</script>

<template>
    <PageFrame guide="timetable.guide.portal" :title="t('timetable.portal.title')" :description="data?.student ? t('timetable.portal.text', { name: data.student.name }) : ''" width="full">
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="5" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('timetable.portal.no_student')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <section v-else-if="data && !data.timetable" class="card">
            <EmptyState :icon="CalendarClock" :title="t('timetable.portal.not_published_title')" :text="t('timetable.portal.not_published_text')" />
        </section>
        <template v-else-if="data">
            <section v-if="days.includes(data.today)" class="card mb-4 p-4">
                <h2 class="mb-2 text-[15px] font-semibold">{{ t('timetable.portal.today') }}</h2>
                <p v-if="!todayRows.length" class="text-[13.5px] text-muted">{{ t('timetable.portal.today_none') }}</p>
                <ul v-else class="space-y-1.5">
                    <li v-for="item in todayRows" :key="item.row.key" class="rounded-lg bg-brand-soft/50 px-3 py-2 text-[13.5px]">
                        <span class="tabular text-muted">{{ rangeText(item.row.starts_at, item.row.ends_at, number) }}</span>
                        <span v-for="slot in item.slots" :key="slot.id" class="ms-3 font-medium">
                            {{ nameOf(slot.subject_id) }}<span v-if="slot.group_label"> ({{ slot.group_label }})</span>
                            <span v-if="names.teachers?.[slot.teacher_id]" class="font-normal text-muted"> · {{ names.teachers[slot.teacher_id] }}</span>
                            <span v-if="names.rooms?.[slot.room_id]" class="font-normal text-muted"> · {{ names.rooms[slot.room_id].name }}</span>
                        </span>
                    </li>
                </ul>
            </section>
            <h2 class="mb-2 text-[15px] font-semibold">{{ t('timetable.portal.week') }}</h2>
            <WeekGrid :days="days" :rows="rows" :slots="data.slots" :names="names" :today="data.today" />
        </template>
    </PageFrame>
</template>
