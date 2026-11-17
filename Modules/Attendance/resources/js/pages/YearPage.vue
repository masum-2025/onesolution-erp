<script setup>
import { computed, ref, watch } from 'vue';
import { Users } from 'lucide-vue-next';
import { AppField, PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { formatDate, formatNumber } from '@/lib/format';
import { currentOrganization, session } from '@/lib/session';
import { t } from '@/lib/i18n';
import { attendanceApi } from '../api';
import { localDateTime } from '../lib';

/**
 * Staff year (EDU-16, UERP's teacher and employee yearly attendance): one
 * row per employee, one column per month with the days at work, and the
 * year's days at work, late, absent and on leave. Months to come are empty.
 */
const org = currentOrganization();
const attendance = attendanceApi(org.id);
const today = localDateTime(session.me?.context?.settings?.timezone).slice(0, 10);
const from = ref(`${today.slice(0, 4)}-01`);
const page = ref(1);
const list = useResource(() => attendance.yearly({ from: from.value, page: page.value }));
watch(from, () => {
    page.value = 1;
    list.reload();
});
watch(page, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? null);
const pages = computed(() => Math.max(1, Math.ceil((meta.value?.employees ?? 0) / (meta.value?.per_page ?? 50))));
const monthName = (key) => formatDate(`${key}-01T00:00:00Z`, { month: 'short', timeZone: 'UTC' });
const leaveOf = (counts) => (counts.leave ?? 0) + (counts.unpaid_leave ?? 0);

const exported = computed(() => ({
    module: 'attendance',
    page: 'attendance.yearly',
    columns: [
        { key: 'code', label: t('attendance.export.code'), value: (row) => row.employee.code },
        { key: 'name', label: t('attendance.month.employee'), value: (row) => row.employee.name },
        ...(meta.value?.months ?? []).map((key) => ({ key: `m_${key}`, label: monthName(key), type: 'number', value: (row) => row.months[key].attended })),
        { key: 'attended', label: t('attendance.month.attended'), type: 'number', value: (row) => row.totals.attended },
        { key: 'late', label: t('attendance.status.late'), type: 'number', value: (row) => row.totals.late },
        { key: 'absent', label: t('attendance.status.absent'), type: 'number', value: (row) => row.totals.absent },
        { key: 'leave', label: t('attendance.status.leave'), type: 'number', value: (row) => leaveOf(row.totals) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="attendance.guide.yearly" :guide-settings="{ name: 'module-settings', params: { module: 'attendance' } }" :title="t('attendance.yearly.title')" :description="t('attendance.yearly.text', { unit: org.name })" width="full" :export="exported">
        <div class="mb-4 print:hidden">
            <AppField :label="t('attendance.yearly.from')" :hint="t('attendance.yearly.from_hint')">
                <template #default="{ id }">
                    <input :id="id" v-model="from" type="month" class="field-input w-auto" :max="today.slice(0, 7)" />
                </template>
            </AppField>
        </div>
        <section class="card">
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="6" />
            <ErrorState v-else-if="list.error.value" compact :error="list.error.value" @retry="list.reload()" />
            <EmptyState v-else-if="!rows.length" :icon="Users" :title="t('attendance.today.empty')" :text="t('attendance.today.empty_text')" compact />
            <div v-else class="overflow-x-auto">
                <table class="w-full text-[12.5px]">
                    <caption class="sr-only">{{ t('attendance.yearly.caption', { from: meta.from, to: meta.to }) }}</caption>
                    <thead class="text-[11.5px] text-muted">
                        <tr>
                            <th scope="col" class="sticky start-0 z-10 border-b border-line bg-surface px-4 py-2 text-start font-medium">{{ t('attendance.month.employee') }}</th>
                            <th v-for="key in meta.months" :key="key" scope="col" class="border-b border-line px-1.5 py-2 text-center font-medium">{{ monthName(key) }}</th>
                            <th scope="col" class="border-b border-line px-2 py-2 text-end font-medium">{{ t('attendance.month.attended') }}</th>
                            <th scope="col" class="border-b border-line px-2 py-2 text-end font-medium">{{ t('attendance.status.late') }}</th>
                            <th scope="col" class="border-b border-line px-2 py-2 text-end font-medium">{{ t('attendance.status.absent') }}</th>
                            <th scope="col" class="border-b border-line px-3 py-2 text-end font-medium">{{ t('attendance.status.leave') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="row.employee.id">
                            <th scope="row" class="sticky start-0 z-10 max-w-48 truncate border-b border-line bg-surface px-4 py-1.5 text-start text-[13px] font-medium">{{ row.employee.name }}</th>
                            <td v-for="key in meta.months" :key="key" class="tabular border-b border-line px-1.5 text-center" :class="row.months[key].attended ? '' : 'text-faint'">
                                {{ formatNumber(row.months[key].attended) }}<span v-if="row.months[key].absent" class="ms-0.5 text-bad">·{{ formatNumber(row.months[key].absent) }}</span>
                            </td>
                            <td class="tabular border-b border-line px-2 text-end font-semibold">{{ formatNumber(row.totals.attended) }}</td>
                            <td class="tabular border-b border-line px-2 text-end">{{ formatNumber(row.totals.late) }}</td>
                            <td class="tabular border-b border-line px-2 text-end">{{ formatNumber(row.totals.absent) }}</td>
                            <td class="tabular border-b border-line px-3 text-end">{{ formatNumber(leaveOf(row.totals)) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <footer class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line px-5 py-3 text-[12px] text-muted">
                <span>{{ t('attendance.yearly.legend') }}</span>
                <span class="flex-1"></span>
                <span v-if="pages > 1" class="contents print:hidden">
                    <AppButton size="sm" variant="ghost" :disabled="page <= 1" @click="page--">{{ t('attendance.common.previous') }}</AppButton>
                    <span>{{ t('attendance.common.page', { page: formatNumber(page), pages: formatNumber(pages) }) }}</span>
                    <AppButton size="sm" variant="ghost" :disabled="page >= pages" @click="page++">{{ t('attendance.common.next') }}</AppButton>
                </span>
            </footer>
        </section>
    </PageFrame>
</template>
