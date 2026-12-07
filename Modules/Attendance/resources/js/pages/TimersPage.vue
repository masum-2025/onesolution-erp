<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ClipboardCheck, Timer } from 'lucide-vue-next';
import { DateInput, ListPager, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { formatDate, formatNumber } from '@/lib/format';
import { currentOrganization, session } from '@/lib/session';
import { t } from '@/lib/i18n';
import { attendanceApi } from '../api';
import { durationParts, localDateTime, timerTone } from '../lib';
import TimerReviewDialog from '../components/TimerReviewDialog.vue';

/**
 * Timers of the unit's people: the ones to look at (nobody ended them, or a
 * long break), or all of some days. People who decide corrections settle
 * them; never their own.
 */
const org = currentOrganization();
const attendance = attendanceApi(org.id);
const zone = session.me?.context?.settings?.timezone;
const route = useRoute();

const picked = /^\d{4}-\d{2}-\d{2}$/.test(route.query.date ?? '') ? route.query.date : null;
const today = localDateTime(zone).slice(0, 10);
const tab = ref(picked ? 'all' : 'waiting');
const from = ref(picked ?? today);
const to = ref(picked ?? today);
const page = ref(1);

const query = computed(() => (tab.value === 'waiting' ? { waiting: 1 } : { from: from.value, to: to.value }));
const list = useResource(() => attendance.timers({ ...query.value, page: page.value }));
const items = computed(() => list.data.value?.data ?? []);
const pages = computed(() => Math.max(1, Math.ceil((list.data.value?.meta.total ?? 0) / (list.data.value?.meta.per_page ?? 50))));
watch(query, () => {
    page.value = 1;
    if (tab.value === 'waiting' || (from.value && to.value)) list.reload();
});

function go(number) {
    page.value = number;
    list.reload();
}

const reviewing = ref(null);
function reviewed() {
    reviewing.value = null;
    list.reload();
}

const time = (iso) => (iso ? formatDate(iso, { timeStyle: 'short' }) : '—');
const duration = (minutes) => t('attendance.duration', durationParts(minutes));
// The end of a timer that stopped by itself is the limit, not when the work ended.
const ended = (item) => (item.status === 'held' ? null : item.ended_at);

// Visits made in the timer (Field force on; people without visits show none).
const visits = (item) => (item.visits?.visits ? t('attendance.timers.visits', { visits: formatNumber(item.visits.visits), orders: formatNumber(item.visits.orders) }) : '');

// Export and print: every page of what is shown. Never the places.
const exported = computed(() => ({
    module: 'attendance',
    page: 'attendance.timers',
    columns: [
        { key: 'employee_code', label: t('attendance.export.code') },
        { key: 'employee_name', label: t('attendance.month.employee') },
        { key: 'work_date', label: t('attendance.export.date'), type: 'date' },
        { key: 'started_at', label: t('attendance.export.in'), value: (item) => time(item.started_at) },
        { key: 'ended_at', label: t('attendance.export.out'), value: (item) => (ended(item) ? time(ended(item)) : '') },
        { key: 'break_seconds', label: t('attendance.timers.break'), value: (item) => Math.floor(item.break_seconds / 60) },
        { key: 'worked_minutes', label: t('attendance.export.worked'), value: (item) => (item.worked_minutes ? duration(item.worked_minutes) : '') },
        ...(items.value.some((item) => item.visits)
            ? [
                  { key: 'visits', label: t('attendance.timers.visits_column'), type: 'number', value: (item) => item.visits?.visits ?? 0 },
                  { key: 'orders', label: t('attendance.timers.orders_column'), type: 'number', value: (item) => item.visits?.orders ?? 0 },
              ]
            : []),
        { key: 'status', label: t('attendance.export.status'), value: (item) => t(`attendance.timer.status.${item.status}`) },
        { key: 'review_note', label: t('attendance.export.note') },
    ],
    fetchAll: async (maxRows) => {
        const rows = [];
        for (let number = 1; rows.length <= maxRows; number += 1) {
            const { data, meta } = await attendance.timers({ ...query.value, page: number });
            rows.push(...data);
            if (number * meta.per_page >= meta.total) break;
        }
        return rows;
    },
}));
</script>

<template>
    <PageFrame guide="attendance.guide.timers" :guide-settings="{ name: 'module-settings', params: { module: 'attendance' } }" :title="t('attendance.timers.title')" :description="t('attendance.timers.text', { unit: org.name })" width="full" :export="exported">
        <template #actions>
            <AppSegmented v-model="tab" size="sm" :label="t('attendance.timers.title')" :options="['waiting', 'all'].map((value) => ({ value, label: t(`attendance.timers.${value}`) }))" />
        </template>

        <section v-if="tab === 'all'" class="card mb-5 flex flex-wrap items-end gap-4 p-5 print:hidden">
            <AppField v-slot="{ id }" :label="t('attendance.timers.from')" class="w-44"><DateInput :id="id" v-model="from" :max="to" /></AppField>
            <AppField v-slot="{ id }" :label="t('attendance.timers.to')" class="w-44"><DateInput :id="id" v-model="to" :min="from" /></AppField>
        </section>

        <section class="card">
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" compact :error="list.error.value" @retry="list.reload()" />
            <EmptyState v-else-if="!items.length" :icon="tab === 'waiting' ? ClipboardCheck : Timer" :title="t(`attendance.timers.empty_${tab}`)" compact />
            <ul v-else class="divide-y divide-line">
                <li v-for="item in items" :key="item.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                    <div class="min-w-0 flex-1 basis-56">
                        <p class="truncate text-[14px] font-medium">
                            {{ item.employee_name }}
                            <span class="font-normal text-muted">· {{ formatDate(`${item.work_date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) }}</span>
                        </p>
                        <p class="tabular text-[13px] text-muted">
                            {{ time(item.started_at) }} – {{ time(ended(item)) }}
                            <template v-if="item.break_seconds >= 60"> · {{ t('attendance.timer.break_of', { time: duration(Math.floor(item.break_seconds / 60)) }) }}</template>
                            <template v-if="item.worked_minutes"> · {{ duration(item.worked_minutes) }}</template>
                            <template v-if="visits(item)"> · {{ visits(item) }}</template>
                        </p>
                        <p v-if="item.review_note" class="text-[12.5px] text-muted">“{{ item.review_note }}”</p>
                    </div>
                    <AppBadge v-if="item.waiting" tone="warn">{{ t(`attendance.timers.flag.${item.flag}`) }}</AppBadge>
                    <AppBadge v-else :tone="timerTone(item.status)">{{ t(`attendance.timer.status.${item.status}`) }}</AppBadge>
                    <AppButton v-if="item.can_review" size="sm" :variant="item.waiting ? 'primary' : 'ghost'" :icon="ClipboardCheck" @click="reviewing = item">{{ t('attendance.timers.review') }}</AppButton>
                </li>
            </ul>
            <ListPager class="px-5 pb-3 print:hidden" :page="page" :pages="pages" @go="go" />
        </section>

        <TimerReviewDialog :timer="reviewing" :attendance="attendance" :zone="zone" @close="reviewing = null" @done="reviewed" />
    </PageFrame>
</template>
