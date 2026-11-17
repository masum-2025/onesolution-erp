<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { CalendarDays, CalendarPlus, ChevronLeft, ChevronRight, List, Palmtree } from 'lucide-vue-next';
import { AppButton, AppSegmented, EmptyState, ErrorState, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { readPref, writePref } from '@/lib/storage';
import { textIn } from '@/lib/texts';
import { i18n, t } from '@/lib/i18n';
import { calendarApi } from '../api';
import { useCalendarSetup } from '../setup';
import { byDay, extraDates, gridSpan, itemKey, itemsOn, monthEnd, monthStart, toDate } from '../lib';
import MonthGrid from '../components/MonthGrid.vue';
import ItemCard from '../components/ItemCard.vue';
import EventDialog from '../components/EventDialog.vue';

/**
 * The calendar: a month (or a list) of events, students' holidays, staff
 * days off and exam days, each kind a colour, with the Bangla and Hijri dates
 * by rule. Picking a day lists what is on; who manages adds and changes
 * events. Kinds can be hidden (remembered in this browser).
 */
const route = useRoute();
const router = useRouter();
const api = calendarApi(currentOrganization().id);
const setup = useCalendarSetup();
const month = ref(/^\d{4}-\d{2}$/.test(String(route.query.month ?? '')) ? `${route.query.month}-01` : '');
const selected = ref('');
const view = ref(readPref('calendar-view', 'month') === 'list' ? 'list' : 'month');
watch(view, (value) => writePref('calendar-view', value));
const SOURCES = ['event', 'school_holiday', 'staff_holiday', 'exam'];
const hidden = ref(new Set(String(readPref('calendar-hidden', '')).split(',').filter((key) => SOURCES.includes(key))));

const weekStart = computed(() => setup.rules.value.week_start ?? 'sat');
const span = computed(() => (month.value ? gridSpan(month.value, weekStart.value) : null));
const agenda = useResource(() => (span.value ? api.agenda(span.value.from, span.value.to) : Promise.resolve(null)));
watch(() => setup.today.value, (today) => {
    if (today && !month.value) {
        month.value = monthStart(today);
        selected.value = today;
    }
}, { immediate: true });
watch(month, (value) => {
    router.replace({ query: { ...route.query, month: value.slice(0, 7) } });
    agenda.reload();
});

const all = computed(() => agenda.data.value?.data ?? []);
const names = computed(() => agenda.data.value?.meta ?? {});
const items = computed(() => all.value.filter((item) => !hidden.value.has(item.source)));
const shownSources = computed(() => SOURCES.filter((source) => source === 'event'
    || (source === 'school_holiday' && setup.sources.value.school)
    || (source === 'staff_holiday' && setup.sources.value.staff)
    || (source === 'exam' && setup.sources.value.exams)));
const extras = computed(() => setup.rules.value.extra_dates ?? []);
const monthTitle = computed(() => (month.value ? new Intl.DateTimeFormat(i18n.locale === 'bn' ? 'bn-BD' : i18n.locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(toDate(month.value)) : ''));
const dayItems = computed(() => (selected.value ? itemsOn(items.value, selected.value) : []));
const listed = computed(() => (month.value ? byDay(items.value, month.value, monthEnd(month.value)) : []));
const titleOf = (item) => item.title;

function toggle(source) {
    const next = new Set(hidden.value);
    if (next.has(source)) next.delete(source);
    else next.add(source);
    hidden.value = next;
    writePref('calendar-hidden', [...next].join(','));
}
function go(step) {
    month.value = monthStart(month.value, step);
    selected.value = '';
}
function goToday() {
    month.value = monthStart(setup.today.value);
    selected.value = setup.today.value;
}

// The event dialog: ?new=1 opens it (the quick action).
const dialog = ref({ open: false, event: null });
const openNew = () => { dialog.value = { open: true, event: null }; };
const openEdit = (event) => { dialog.value = { open: true, event }; };
watch(() => route.query.new, (value) => {
    if (value && setup.can('manage')) {
        openNew();
        router.replace({ query: { ...route.query, new: undefined } });
    }
}, { immediate: true });
watch(() => setup.data.value, () => {
    if (route.query.new && setup.can('manage')) openNew();
});

const exported = computed(() => ({
    module: 'calendar',
    page: 'calendar.month',
    columns: [
        { key: 'starts_on', label: t('calendar.fields.starts_on'), type: 'date' },
        { key: 'ends_on', label: t('calendar.fields.ends_on'), type: 'date' },
        { key: 'title', label: t('calendar.fields.title'), value: (row) => textIn(row.title) },
        { key: 'source', label: t('calendar.fields.what'), value: (row) => (row.source === 'event' ? t(`calendar.kinds.${row.kind}`) : t(`calendar.sources.${row.source}`)) },
        { key: 'starts_at', label: t('calendar.fields.starts_at') },
        { key: 'place', label: t('calendar.fields.place') },
    ],
    rows: month.value ? items.value.filter((item) => item.ends_on >= month.value && item.starts_on <= monthEnd(month.value)) : [],
}));
</script>

<template>
    <PageFrame
        guide="calendar.guide.month"
        :guide-settings="{ name: 'module-settings', params: { module: 'calendar' } }"
        :title="t('calendar.month.title')"
        :description="t('calendar.month.text')"
        width="full"
        :export="exported"
    >
        <template #actions>
            <AppButton v-if="setup.can('school_holidays') || setup.can('staff_holidays')" class="print:hidden" :icon="Palmtree" :to="{ name: 'calendar-holidays' }">{{ t('calendar.month.holidays') }}</AppButton>
            <AppButton v-if="setup.can('manage')" class="print:hidden" variant="primary" :icon="CalendarPlus" @click="openNew">{{ t('calendar.month.new_event') }}</AppButton>
        </template>

        <SkeletonRows v-if="setup.loading.value && !setup.data.value" :rows="6" />
        <ErrorState v-else-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <template v-else-if="month">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3 print:hidden">
                <div class="flex items-center gap-1">
                    <AppButton size="icon-sm" variant="ghost" :icon="ChevronLeft" :aria-label="t('calendar.month.previous')" class="rtl:rotate-180" @click="go(-1)" />
                    <h2 class="min-w-[9rem] text-center text-[16px] font-semibold text-fg">{{ monthTitle }}</h2>
                    <AppButton size="icon-sm" variant="ghost" :icon="ChevronRight" :aria-label="t('calendar.month.next')" class="rtl:rotate-180" @click="go(1)" />
                    <AppButton size="sm" class="ms-2" @click="goToday">{{ t('calendar.month.today') }}</AppButton>
                </div>
                <AppSegmented v-model="view" size="sm" :label="t('calendar.month.view')" :options="[{ value: 'month', label: t('calendar.month.view_month'), icon: CalendarDays }, { value: 'list', label: t('calendar.month.view_list'), icon: List }]" />
            </div>
            <h2 class="mb-2 hidden text-[16px] font-semibold print:block">{{ monthTitle }}</h2>
            <div v-if="shownSources.length > 1" class="mb-3 flex flex-wrap gap-2 print:hidden" role="group" :aria-label="t('calendar.month.show')">
                <button
                    v-for="source in shownSources"
                    :key="source"
                    type="button"
                    class="rounded-full px-3 py-1 text-[12.5px] font-medium ring-1 ring-inset transition"
                    :class="hidden.has(source) ? 'text-muted ring-line line-through' : 'bg-subtle text-fg ring-line-strong'"
                    :aria-pressed="!hidden.has(source)"
                    @click="toggle(source)"
                >{{ t(`calendar.filters.${source}`) }}</button>
            </div>

            <ErrorState v-if="agenda.error.value" :error="agenda.error.value" @retry="agenda.reload()" />
            <SkeletonRows v-else-if="agenda.loading.value && !agenda.data.value" :rows="6" />
            <template v-else-if="view === 'month'">
                <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
                    <MonthGrid :month="month" :items="items" :week-start="weekStart" :extras="extras" :today="setup.today.value" :selected="selected" :title-of="titleOf" @pick="selected = $event" />
                    <section class="card p-4" aria-live="polite">
                        <template v-if="selected">
                            <h2 class="text-[15px] font-semibold text-fg">{{ formatDate(selected, { dateStyle: 'full' }) }}</h2>
                            <p v-if="extras.length" class="text-[12.5px] text-muted">{{ extraDates(selected, extras, i18n.locale, true).join(' · ') }}</p>
                            <div class="mt-3 space-y-2">
                                <p v-if="!dayItems.length" class="text-[13px] text-muted">{{ t('calendar.month.nothing_on') }}</p>
                                <ItemCard v-for="item in dayItems" :key="itemKey(item)" :item="item" :names="names" show-audience @edit="openEdit" />
                            </div>
                            <AppButton v-if="setup.can('manage')" class="mt-3 print:hidden" size="sm" :icon="CalendarPlus" @click="dialog = { open: true, event: null }">{{ t('calendar.month.add_on_day') }}</AppButton>
                        </template>
                        <p v-else class="text-[13px] text-muted">{{ t('calendar.month.pick_day') }}</p>
                    </section>
                </div>
            </template>
            <template v-else>
                <section v-if="!listed.length" class="card">
                    <EmptyState :icon="CalendarDays" :title="t('calendar.month.empty_title')" :text="setup.can('manage') ? t('calendar.month.empty_text') : t('calendar.month.empty_read')" />
                </section>
                <div v-else class="space-y-4">
                    <section v-for="group in listed" :key="group.day">
                        <h3 class="mb-1.5 text-[13px] font-semibold text-fg-2">
                            {{ formatDate(group.day, { dateStyle: 'full' }) }}
                            <span v-if="extras.length" class="ms-1 font-normal text-muted">· {{ extraDates(group.day, extras, i18n.locale, true).join(' · ') }}</span>
                        </h3>
                        <div class="space-y-2">
                            <ItemCard v-for="item in group.items" :key="itemKey(item)" :item="item" :names="names" show-audience @edit="openEdit" />
                        </div>
                    </section>
                </div>
            </template>
        </template>

        <EventDialog :open="dialog.open" :event="dialog.event" :day="selected" @close="dialog.open = false" @saved="agenda.reload()" @removed="agenda.reload()" />
    </PageFrame>
</template>
