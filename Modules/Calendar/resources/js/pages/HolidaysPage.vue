<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { CalendarCheck, Download, Moon, Palmtree, Plus, Trash2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, DateInput, EmptyState, ErrorState, PageFrame, SkeletonRows, TranslatedFields, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { latinDigits } from '@/lib/numbers';
import { textIn } from '@/lib/texts';
import { i18n, t } from '@/lib/i18n';
import { calendarApi } from '../api';
import { useCalendarSetup } from '../setup';
import { banglaDateText, itemKey } from '../lib';

/**
 * The year's holidays: students' (kept by Student attendance) and staff's
 * (kept by Attendance), added by hand or imported from the country's public
 * holiday list, where days that follow the moon can be moved first. Each
 * kind needs that module's own permission too; the page shows only what
 * the person may do.
 */
const api = calendarApi(currentOrganization().id);
const setup = useCalendarSetup();
const year = ref(new Date().getUTCFullYear());
watch(() => setup.today.value, (today) => { if (today) year.value = Number(today.slice(0, 4)); }, { immediate: true });
const years = computed(() => [...new Set([year.value - 1, year.value, year.value + 1, ...setup.publicYears.value])].sort());
const targets = computed(() => ['school', 'staff'].filter((target) => setup.can(`${target}_holidays`)));

const list = useResource(() => api.agenda(`${year.value}-01-01`, `${year.value}-12-31`));
const holidays = computed(() => (list.data.value?.data ?? []).filter((item) => item.source === 'school_holiday' || item.source === 'staff_holiday'));
const names = computed(() => list.data.value?.meta ?? {});
const publicList = useResource(() => (targets.value.length && setup.publicYears.value.includes(year.value) ? api.publicHolidays(year.value) : Promise.resolve(null)));
watch(year, () => { list.reload(); publicList.reload(); });
watch(() => setup.data.value, () => publicList.reload());

const range = (item) => (item.ends_on && item.ends_on !== item.starts_on ? t('calendar.item.days', { from: formatDate(item.starts_on), to: formatDate(item.ends_on) }) : formatDate(item.starts_on));

async function remove(item) {
    const target = item.source === 'school_holiday' ? 'school' : 'staff';
    const yes = await confirmAction({ title: t('calendar.holidays.remove_title'), message: t(`calendar.holidays.remove_text_${target}`, { name: textIn(item.title) }), confirmLabel: t('calendar.actions.remove'), danger: true });
    if (!yes) return;
    try {
        await api.removeHoliday(target, item.id);
        toast.success(t('calendar.holidays.removed'));
        list.reload();
        publicList.reload();
    } catch (error) {
        toast.error(error.message);
    }
}

// Adding by hand.
const add = reactive({ open: false, saving: false, errors: {}, form: null });
function openAdd() {
    Object.assign(add, { open: true, saving: false, errors: {}, form: { name: {}, starts_on: setup.today.value, ends_on: '', targets: [...targets.value], level_ids: [] } });
}
async function saveAdd() {
    add.saving = true;
    add.errors = {};
    try {
        const form = add.form;
        const answer = await api.addHoliday({
            targets: form.targets, name: form.name, starts_on: latinDigits(form.starts_on), ends_on: form.ends_on ? latinDigits(form.ends_on) : null,
            level_ids: form.targets.includes('school') ? form.level_ids : [],
        });
        toast.success(answer.message ?? t('calendar.holidays.added'));
        add.open = false;
        list.reload();
        publicList.reload();
    } catch (error) {
        add.errors = error.errors ?? {};
        if (!error.errors) toast.error(error.message);
    } finally {
        add.saving = false;
    }
}

// Importing the public list.
const days = computed(() => publicList.data.value?.data?.days ?? []);
const picks = reactive({});
watch(days, (list) => {
    for (const key of Object.keys(picks)) delete picks[key];
    for (const day of list) picks[day.key] = { on: !(day.in_school && day.in_staff), starts_on: day.on, ends_on: day.ends_on };
}, { immediate: true });
const importTargets = ref([]);
watch(targets, (value) => { importTargets.value = [...value]; }, { immediate: true });
const chosen = computed(() => days.value.filter((day) => picks[day.key]?.on));
const importing = ref(false);
async function runImport() {
    importing.value = true;
    try {
        const answer = await api.importHolidays({
            year: year.value,
            targets: importTargets.value,
            days: chosen.value.map((day) => ({ key: day.key, starts_on: latinDigits(picks[day.key].starts_on), ends_on: picks[day.key].ends_on ? latinDigits(picks[day.key].ends_on) : null })),
        });
        toast.success(answer.message);
        list.reload();
        publicList.reload();
    } catch (error) {
        toast.error(Object.values(error.errors ?? {})[0]?.[0] ?? error.message);
    } finally {
        importing.value = false;
    }
}

const exported = computed(() => ({
    module: 'calendar',
    page: 'calendar.holidays',
    columns: [
        { key: 'starts_on', label: t('calendar.fields.starts_on'), type: 'date' },
        { key: 'ends_on', label: t('calendar.fields.ends_on'), type: 'date' },
        { key: 'title', label: t('calendar.fields.name'), value: (row) => textIn(row.title) },
        { key: 'for', label: t('calendar.holidays.for'), value: (row) => t(`calendar.sources.${row.source}`) },
    ],
    rows: holidays.value,
}));
</script>

<template>
    <PageFrame
        guide="calendar.guide.holidays"
        :guide-settings="{ name: 'module-settings', params: { module: 'calendar' } }"
        :title="t('calendar.holidays.title')"
        :description="t('calendar.holidays.text')"
        :export="exported"
    >
        <template v-if="targets.length" #actions>
            <AppButton class="print:hidden" variant="primary" :icon="Plus" @click="openAdd">{{ t('calendar.holidays.add') }}</AppButton>
        </template>

        <SkeletonRows v-if="setup.loading.value && !setup.data.value" :rows="5" />
        <ErrorState v-else-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <template v-else>
            <AppField v-slot="{ id }" class="mb-4 w-40 print:hidden" :label="t('calendar.fields.year')">
                <select :id="id" v-model.number="year" class="field-input">
                    <option v-for="value in years" :key="value" :value="value">{{ formatNumber(value, { useGrouping: false }) }}</option>
                </select>
            </AppField>

            <section v-if="!targets.length" class="card mb-4 p-4 text-[13px] text-fg-2">{{ t('calendar.holidays.read_only') }}</section>

            <!-- The country's public holidays to import. -->
            <section v-if="targets.length && days.length" class="card mb-5 p-4 print:hidden">
                <h2 class="text-[15px] font-semibold text-fg">{{ t('calendar.holidays.public_title', { year: formatNumber(year, { useGrouping: false }) }) }}</h2>
                <p class="mt-0.5 text-[12.5px] text-muted">{{ t('calendar.holidays.public_text') }}</p>
                <ul class="mt-3 divide-y divide-line">
                    <li v-for="day in days" :key="day.key" class="flex flex-wrap items-center gap-3 py-2.5">
                        <label class="flex min-w-0 flex-1 items-center gap-2.5">
                            <input v-model="picks[day.key].on" type="checkbox" class="size-4" />
                            <span class="min-w-0">
                                <span class="block text-[13.5px] font-medium text-fg">{{ textIn(day.name) }}</span>
                                <span class="flex flex-wrap gap-1.5 pt-0.5">
                                    <AppBadge v-if="day.moon" tone="warn" :icon="Moon">{{ t('calendar.holidays.moon') }}</AppBadge>
                                    <AppBadge v-if="day.in_school" tone="ok">{{ t('calendar.holidays.in_school') }}</AppBadge>
                                    <AppBadge v-if="day.in_staff" tone="ok">{{ t('calendar.holidays.in_staff') }}</AppBadge>
                                </span>
                            </span>
                        </label>
                        <div class="flex items-center gap-2">
                            <DateInput v-model="picks[day.key].starts_on" class="w-40" :aria-label="t('calendar.fields.starts_on')" />
                            <span class="text-muted">–</span>
                            <DateInput v-model="picks[day.key].ends_on" class="w-40" :min="picks[day.key].starts_on" :aria-label="t('calendar.fields.ends_on')" />
                        </div>
                    </li>
                </ul>
                <p v-if="publicList.data.value?.data?.source" class="mt-2 text-[12px] text-muted">{{ t('calendar.holidays.source', { source: publicList.data.value.data.source }) }}</p>
                <div class="mt-3 flex flex-wrap items-center gap-4">
                    <label v-for="target in targets" :key="target" class="inline-flex items-center gap-2 text-[13px]">
                        <input v-model="importTargets" type="checkbox" :value="target" class="size-4" />{{ t(`calendar.holidays.into_${target}`) }}
                    </label>
                    <AppButton variant="primary" :icon="Download" :loading="importing" :disabled="!chosen.length || !importTargets.length" @click="runImport">
                        {{ t('calendar.holidays.import', { n: formatNumber(chosen.length) }) }}
                    </AppButton>
                </div>
            </section>

            <!-- This year's holidays. -->
            <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('calendar.holidays.this_year', { year: formatNumber(year, { useGrouping: false }) }) }}</h2>
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
            <section v-else-if="!holidays.length" class="card">
                <EmptyState :icon="Palmtree" :title="t('calendar.holidays.empty_title')" :text="targets.length ? t('calendar.holidays.empty_text') : t('calendar.holidays.empty_read')" />
            </section>
            <section v-else class="card divide-y divide-line">
                <div v-for="item in holidays" :key="itemKey(item)" class="flex flex-wrap items-center gap-3 px-4 py-2.5">
                    <CalendarCheck class="size-4 shrink-0" :class="item.source === 'school_holiday' ? 'text-bad' : 'text-warn'" aria-hidden="true" />
                    <div class="min-w-0 flex-1">
                        <p class="text-[13.5px] font-medium text-fg">{{ textIn(item.title) }}</p>
                        <p class="text-[12.5px] text-muted tabular">
                            {{ range(item) }}<span v-if="i18n.locale === 'bn'"> · {{ banglaDateText(item.starts_on, 'bn') }}</span>
                            <template v-if="item.level_ids?.length"> · {{ item.level_ids.map((id) => textIn(names.levels?.[id]?.name)).filter(Boolean).join(', ') }}</template>
                        </p>
                    </div>
                    <AppBadge :tone="item.source === 'school_holiday' ? 'bad' : 'warn'">{{ t(`calendar.sources.${item.source}`) }}</AppBadge>
                    <AppButton
                        v-if="setup.can(item.source === 'school_holiday' ? 'school_holidays' : 'staff_holidays')"
                        class="print:hidden"
                        size="icon-sm"
                        variant="ghost"
                        :icon="Trash2"
                        :aria-label="t('calendar.actions.remove')"
                        @click="remove(item)"
                    />
                </div>
            </section>
        </template>

        <AppDialog :open="add.open" :icon="Palmtree" :title="t('calendar.holidays.add')" :description="t('calendar.holidays.add_text')" @close="add.open = false">
            <form v-if="add.form" id="calendar-holiday" class="grid gap-4 sm:grid-cols-2" @submit.prevent="saveAdd">
                <div class="sm:col-span-2">
                    <TranslatedFields v-model="add.form.name" :label="t('calendar.fields.name')" required :maxlength="80" :errors="add.errors" error-prefix="name" autofocus />
                </div>
                <AppField v-slot="{ id }" :label="t('calendar.fields.starts_on')" :error="add.errors.starts_on?.[0]">
                    <DateInput :id="id" v-model="add.form.starts_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('calendar.fields.ends_on')" :hint="t('calendar.event.one_day_hint')" :error="add.errors.ends_on?.[0]" optional>
                    <DateInput :id="id" v-model="add.form.ends_on" :min="add.form.starts_on" />
                </AppField>
                <fieldset class="sm:col-span-2">
                    <legend class="mb-1 text-[13px] font-medium text-fg">{{ t('calendar.holidays.for') }}</legend>
                    <div class="flex flex-wrap gap-4">
                        <label v-for="target in targets" :key="target" class="inline-flex items-center gap-2 text-[13px]">
                            <input v-model="add.form.targets" type="checkbox" :value="target" class="size-4" />{{ t(`calendar.holidays.into_${target}`) }}
                        </label>
                    </div>
                    <p v-if="add.errors.targets?.[0]" class="mt-1 text-[12.5px] text-bad">{{ add.errors.targets[0] }}</p>
                </fieldset>
                <fieldset v-if="add.form.targets.includes('school') && setup.levels.value.length" class="sm:col-span-2 rounded-xl border border-line p-3">
                    <legend class="px-1 text-[13px] font-medium text-fg">{{ t('calendar.fields.classes') }}</legend>
                    <p class="mb-2 text-[12.5px] text-muted">{{ t('calendar.holidays.classes_hint') }}</p>
                    <div class="flex flex-wrap gap-x-4 gap-y-2">
                        <label v-for="level in setup.levels.value" :key="level.id" class="inline-flex items-center gap-2 text-[13px]">
                            <input v-model="add.form.level_ids" type="checkbox" :value="level.id" class="size-4" />{{ textIn(level.name) }}
                        </label>
                    </div>
                </fieldset>
            </form>
            <template #footer>
                <AppButton @click="add.open = false">{{ t('calendar.actions.cancel') }}</AppButton>
                <AppButton type="submit" form="calendar-holiday" variant="primary" :loading="add.saving" :disabled="!add.form?.targets.length">{{ t('calendar.actions.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
