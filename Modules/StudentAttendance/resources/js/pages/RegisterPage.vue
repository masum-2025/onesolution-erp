<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ChevronLeft, ChevronRight, Download, Printer, TableProperties } from 'lucide-vue-next';
import { AppSegmented, PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { currentOrganization } from '@/lib/session';
import { readPref, writePref } from '@/lib/storage';
import { useResource } from '@/lib/useResource';
import { formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { attendanceApi } from '../api';
import { useAttendanceSetup } from '../setup';
import { addMonths, attendedPercent, monthLabel, statusTone } from '../lib';

/**
 * A section's month as a register: one row per student (roll order), one
 * column per school day (days attendance was taken), each cell a letter on
 * its colour, and the month's totals. Downloads as CSV for the office and
 * prints on paper. The section is remembered.
 *
 * ?view=year (EDU-16): the section's twelve months from a month (January,
 * or the month the session starts): school days and each student's days
 * present out of school days per month, with the year's totals.
 */
const api = attendanceApi(currentOrganization().id);
const setup = useAttendanceSetup();
const route = useRoute();
const router = useRouter();
const view = computed({
    get: () => (route.query.view === 'year' ? 'year' : 'month'),
    set: (value) => router.replace({ query: { ...route.query, view: value === 'year' ? 'year' : undefined } }),
});
const sectionId = ref(readPref('sta.register.section', ''));
const month = ref('');
const from = ref('');
watch(() => setup.today.value, (today) => {
    if (!month.value && today) month.value = today.slice(0, 7);
    if (!from.value && today) from.value = `${today.slice(0, 4)}-01`;
}, { immediate: true });
watch(() => setup.sections.value, (sections) => {
    if (sections.length && !sections.some((section) => section.id === sectionId.value)) sectionId.value = sections[0].id;
}, { immediate: true });
const register = useResource(() => api.register(sectionId.value, month.value), { immediate: false });
const yearly = useResource(() => api.yearly(sectionId.value, from.value), { immediate: false });
watch([sectionId, month, from, view], ([section, value, start, shown]) => {
    if (!section) return;
    writePref('sta.register.section', section);
    if (shown === 'year' && start) yearly.reload();
    if (shown === 'month' && value) register.reload();
}, { immediate: true });

const year = computed(() => yearly.data.value?.data ?? null);
const yearExport = computed(() => (view.value === 'year' && year.value ? {
    module: 'student_attendance',
    page: 'student_attendance.yearly',
    columns: [
        { key: 'roll', label: t('student_attendance.register.roll'), type: 'number' },
        { key: 'name', label: t('student_attendance.register.student') },
        ...year.value.months.map((key) => ({ key: `m_${key}`, label: monthLabel(key), value: (row) => `${row.months[key].present}/${row.months[key].days}` })),
        { key: 'present', label: t('student_attendance.short.present'), type: 'number', value: (row) => row.totals.present },
        { key: 'absent', label: t('student_attendance.short.absent'), type: 'number', value: (row) => row.totals.absent },
        { key: 'late', label: t('student_attendance.short.late'), type: 'number', value: (row) => row.totals.late },
        { key: 'leave', label: t('student_attendance.short.leave'), type: 'number', value: (row) => row.totals.leave },
        { key: 'days', label: t('student_attendance.register.days'), type: 'number', value: (row) => row.totals.days },
    ],
    rows: year.value.students,
} : null));

const data = computed(() => register.data.value?.data ?? null);
const sectionName = (section) => [textIn(section.level ?? {}), section.name].filter(Boolean).join(' · ');
const CELL = {
    ok: 'bg-ok-soft text-ok',
    bad: 'bg-bad-soft text-bad',
    warn: 'bg-warn-soft text-warn',
    brand: 'bg-brand-soft text-brand-text',
};
const dayNumber = (date) => formatNumber(Number(date.slice(8, 10)));
// The CSV comes from the server (signed-in session), in the language of the screen.
const download = () => globalThis.location.assign(api.registerCsvUrl(sectionId.value, month.value));
const printIt = () => globalThis.print();
</script>

<template>
    <PageFrame guide="student_attendance.guide.register" :guide-settings="{ name: 'module-settings', params: { module: 'student_attendance' } }" :title="t(view === 'year' ? 'student_attendance.yearly.title' : 'student_attendance.register.title')" :description="t(view === 'year' ? 'student_attendance.yearly.text' : 'student_attendance.register.text')" width="full" :export="yearExport">
        <template v-if="view === 'month'" #actions>
            <AppButton :icon="Printer" class="print:hidden" :disabled="!data?.dates.length" @click="printIt">{{ t('student_attendance.register.print') }}</AppButton>
            <AppButton :icon="Download" class="print:hidden" :disabled="!data?.dates.length" @click="download">{{ t('student_attendance.register.csv') }}</AppButton>
        </template>

        <AppSegmented v-model="view" class="mb-4 print:hidden" :options="[{ value: 'month', label: t('student_attendance.yearly.tab_month') }, { value: 'year', label: t('student_attendance.yearly.tab_year') }]" :label="t('student_attendance.yearly.tab')" />

        <template v-if="view === 'year'">
            <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
                <AppField :label="t('student_attendance.register.section')" class="w-full sm:w-72">
                    <template #default="{ id }">
                        <select :id="id" v-model="sectionId" class="field-input">
                            <option v-for="section in setup.sections.value" :key="section.id" :value="section.id">{{ sectionName(section) }}</option>
                        </select>
                    </template>
                </AppField>
                <AppField :label="t('student_attendance.yearly.from')" :hint="t('student_attendance.yearly.from_hint')">
                    <template #default="{ id }">
                        <input :id="id" v-model="from" type="month" class="field-input w-auto" />
                    </template>
                </AppField>
            </div>
            <SkeletonRows v-if="yearly.loading.value && !yearly.data.value" :rows="6" />
            <ErrorState v-else-if="yearly.error.value" :error="yearly.error.value" @retry="yearly.reload()" />
            <section v-else-if="!setup.sections.value.length" class="card">
                <EmptyState :icon="TableProperties" :title="t('student_attendance.today.no_sections_title')" :text="t('student_attendance.today.no_sections_text')" />
            </section>
            <section v-else-if="year && !year.students.length" class="card">
                <EmptyState :icon="TableProperties" :title="t('student_attendance.yearly.empty_title')" :text="t('student_attendance.yearly.empty_text')" />
            </section>
            <section v-else-if="year" class="card overflow-x-auto">
                <table class="w-full text-[12.5px]">
                    <caption class="sr-only">{{ t('student_attendance.yearly.caption', { section: year.section.name, from: year.from, to: year.to }) }}</caption>
                    <thead class="bg-subtle/60 text-[11.5px] text-muted">
                        <tr>
                            <th scope="col" class="sticky start-0 z-10 bg-subtle px-3 py-2 text-start font-medium">{{ t('student_attendance.register.student') }}</th>
                            <th v-for="key in year.months" :key="key" scope="col" class="px-1.5 py-2 text-center font-medium">
                                {{ monthLabel(key, true) }}
                                <span class="block font-normal text-faint tabular">{{ formatNumber(year.school_days[key] ?? 0) }}</span>
                            </th>
                            <th scope="col" class="px-2 py-2 text-end font-medium">{{ t('student_attendance.short.present') }}</th>
                            <th scope="col" class="px-2 py-2 text-end font-medium">{{ t('student_attendance.short.absent') }}</th>
                            <th scope="col" class="px-2 py-2 text-end font-medium">{{ t('student_attendance.short.leave') }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">%</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="student in year.students" :key="student.id">
                            <th scope="row" class="sticky start-0 z-10 max-w-48 truncate bg-surface px-3 py-1.5 text-start font-medium text-fg">
                                <span class="tabular me-1.5 text-muted">{{ student.roll ? formatNumber(student.roll) : '–' }}</span>{{ student.name }}
                            </th>
                            <td v-for="key in year.months" :key="key" class="tabular px-1.5 text-center" :class="student.months[key].days ? '' : 'text-faint'">
                                {{ student.months[key].days ? `${formatNumber(student.months[key].present)}/${formatNumber(student.months[key].days)}` : '·' }}
                            </td>
                            <td class="tabular px-2 text-end">{{ formatNumber(student.totals.present) }}</td>
                            <td class="tabular px-2 text-end">{{ formatNumber(student.totals.absent) }}</td>
                            <td class="tabular px-2 text-end">{{ formatNumber(student.totals.leave) }}</td>
                            <td class="tabular px-3 text-end font-medium">{{ attendedPercent(student.totals) === null ? '–' : formatNumber(attendedPercent(student.totals)) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p class="border-t border-line px-3 py-2 text-[12px] text-muted">{{ t('student_attendance.yearly.legend') }}</p>
            </section>
        </template>

        <template v-else>
        <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
            <AppField :label="t('student_attendance.register.section')" class="w-full sm:w-72">
                <template #default="{ id }">
                    <select :id="id" v-model="sectionId" class="field-input">
                        <option v-for="section in setup.sections.value" :key="section.id" :value="section.id">{{ sectionName(section) }}</option>
                    </select>
                </template>
            </AppField>
            <div class="flex items-center gap-1.5" role="group" :aria-label="t('student_attendance.register.month')">
                <AppButton size="icon" variant="ghost" :icon="ChevronLeft" :aria-label="t('student_attendance.register.previous_month')" @click="month = addMonths(month, -1)" />
                <input v-model="month" type="month" class="field-input w-auto" :aria-label="t('student_attendance.register.month')" />
                <AppButton size="icon" variant="ghost" :icon="ChevronRight" :aria-label="t('student_attendance.register.next_month')" @click="month = addMonths(month, 1)" />
            </div>
        </div>

        <SkeletonRows v-if="(setup.loading.value && !setup.data.value) || (register.loading.value && !register.data.value)" :rows="6" />
        <ErrorState v-else-if="setup.error.value || register.error.value" :error="setup.error.value || register.error.value" @retry="register.reload()" />
        <section v-else-if="!setup.sections.value.length" class="card">
            <EmptyState :icon="TableProperties" :title="t('student_attendance.today.no_sections_title')" :text="t('student_attendance.today.no_sections_text')" />
        </section>
        <section v-else-if="data && !data.dates.length" class="card">
            <EmptyState :icon="TableProperties" :title="t('student_attendance.register.empty_title')" :text="t('student_attendance.register.empty_text')" />
        </section>
        <section v-else-if="data" class="card overflow-x-auto">
            <table class="w-full text-[12.5px]">
                <caption class="sr-only">{{ t('student_attendance.register.caption', { section: data.section.name, month }) }}</caption>
                <thead class="bg-subtle/60 text-[11.5px] text-muted">
                    <tr>
                        <th scope="col" class="sticky start-0 z-10 bg-subtle px-3 py-2 text-start font-medium">{{ t('student_attendance.register.student') }}</th>
                        <th v-for="date in data.dates" :key="date" scope="col" class="tabular w-8 px-1 py-2 text-center font-medium">{{ dayNumber(date) }}</th>
                        <th scope="col" class="px-2 py-2 text-end font-medium">{{ t('student_attendance.short.present') }}</th>
                        <th scope="col" class="px-2 py-2 text-end font-medium">{{ t('student_attendance.short.absent') }}</th>
                        <th scope="col" class="px-2 py-2 text-end font-medium">{{ t('student_attendance.short.late') }}</th>
                        <th scope="col" class="px-2 py-2 text-end font-medium">{{ t('student_attendance.short.leave') }}</th>
                        <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('student_attendance.register.days') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="student in data.students" :key="student.id">
                        <th scope="row" class="sticky start-0 z-10 max-w-48 truncate bg-surface px-3 py-1.5 text-start font-medium text-fg">
                            <span class="tabular me-1.5 text-muted">{{ student.roll ? formatNumber(student.roll) : '–' }}</span>{{ student.name }}
                        </th>
                        <td v-for="date in data.dates" :key="date" class="p-0.5 text-center">
                            <span
                                v-if="student.days[date]"
                                class="grid h-6 w-7 place-items-center rounded text-[11px] font-semibold"
                                :class="CELL[statusTone(student.days[date])]"
                                :title="t(`student_attendance.status.${student.days[date]}`)"
                            >{{ t(`student_attendance.short.${student.days[date]}`) }}</span>
                            <span v-else class="text-faint" :aria-label="t('student_attendance.register.not_taken')">·</span>
                        </td>
                        <td class="tabular px-2 text-end">{{ formatNumber(student.totals.present) }}</td>
                        <td class="tabular px-2 text-end">{{ formatNumber(student.totals.absent) }}</td>
                        <td class="tabular px-2 text-end">{{ formatNumber(student.totals.late) }}</td>
                        <td class="tabular px-2 text-end">{{ formatNumber(student.totals.leave) }}</td>
                        <td class="tabular px-3 text-end font-medium">{{ formatNumber(student.totals.days) }}</td>
                    </tr>
                </tbody>
            </table>
            <p class="border-t border-line px-3 py-2 text-[12px] text-muted">{{ t('student_attendance.register.legend') }}</p>
        </section>
        </template>
    </PageFrame>
</template>
