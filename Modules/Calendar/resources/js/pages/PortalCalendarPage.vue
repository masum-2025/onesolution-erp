<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { CalendarDays, ChevronLeft, ChevronRight, UserX } from 'lucide-vue-next';
import { AppButton, EmptyState, ErrorState, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate } from '@/lib/format';
import { i18n, t } from '@/lib/i18n';
import { portalCalendarApi } from '../api';
import { byDay, extraDates, gridSpan, itemKey, itemsOn, monthEnd, monthStart, toDate } from '../lib';
import MonthGrid from '../components/MonthGrid.vue';
import ItemCard from '../components/ItemCard.vue';

/**
 * The calendar in the client's portal (or a child's, from the child's
 * record): the month with the class's events, holidays and exam days, and
 * the list of what is coming this month. Read only.
 */
const route = useRoute();
const record = computed(() => route.params.record || null);
const month = ref(monthStart(new Date().toISOString().slice(0, 10)));
const selected = ref('');
// The school's week start comes with the first answer (rule regional.week_start).
const weekStart = ref('sat');
const span = computed(() => gridSpan(month.value, weekStart.value));
const view = useResource(() => portalCalendarApi.show(record.value, span.value.from, span.value.to));
watch([record, month], () => view.reload());
const meta = computed(() => view.data.value?.meta ?? {});
watch(meta, (value) => {
    if (value.week_start && value.week_start !== weekStart.value) {
        weekStart.value = value.week_start;
        view.reload();
    }
    if (value.today && !selected.value) selected.value = value.today;
});
const items = computed(() => view.data.value?.data ?? []);
const extras = computed(() => meta.value.extra_dates ?? []);
const dayItems = computed(() => (selected.value ? itemsOn(items.value, selected.value) : []));
const coming = computed(() => byDay(items.value, meta.value.today && meta.value.today > month.value ? meta.value.today : month.value, monthEnd(month.value)));
const monthTitle = computed(() => new Intl.DateTimeFormat(i18n.locale === 'bn' ? 'bn-BD' : i18n.locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(toDate(month.value)));
const titleOf = (item) => item.title;
const go = (step) => { month.value = monthStart(month.value, step); };
</script>

<template>
    <PageFrame guide="calendar.guide.portal" :title="t('calendar.portal.title')" :description="meta.student ? t('calendar.portal.text', { name: meta.student.name }) : ''" width="full">
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="6" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('calendar.portal.no_student')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <template v-else-if="view.data.value">
            <div class="mb-3 flex items-center gap-1">
                <AppButton size="icon-sm" variant="ghost" :icon="ChevronLeft" :aria-label="t('calendar.month.previous')" class="rtl:rotate-180" @click="go(-1)" />
                <h2 class="min-w-[9rem] text-center text-[16px] font-semibold text-fg">{{ monthTitle }}</h2>
                <AppButton size="icon-sm" variant="ghost" :icon="ChevronRight" :aria-label="t('calendar.month.next')" class="rtl:rotate-180" @click="go(1)" />
            </div>
            <div class="grid gap-4 lg:grid-cols-[1fr_20rem]">
                <MonthGrid :month="month" :items="items" :week-start="weekStart" :extras="extras" :today="meta.today" :selected="selected" :title-of="titleOf" @pick="selected = $event" />
                <section class="card p-4" aria-live="polite">
                    <template v-if="selected">
                        <h2 class="text-[15px] font-semibold text-fg">{{ formatDate(selected, { dateStyle: 'full' }) }}</h2>
                        <p v-if="extras.length" class="text-[12.5px] text-muted">{{ extraDates(selected, extras, i18n.locale, true).join(' · ') }}</p>
                        <div class="mt-3 space-y-2">
                            <p v-if="!dayItems.length" class="text-[13px] text-muted">{{ t('calendar.month.nothing_on') }}</p>
                            <ItemCard v-for="item in dayItems" :key="itemKey(item)" :item="item" :names="meta" />
                        </div>
                    </template>
                </section>
            </div>
            <h2 class="mb-2 mt-5 text-[15px] font-semibold text-fg">{{ t('calendar.portal.coming') }}</h2>
            <section v-if="!coming.length" class="card">
                <EmptyState :icon="CalendarDays" :title="t('calendar.portal.nothing_title')" :text="t('calendar.portal.nothing_text')" />
            </section>
            <div v-else class="space-y-3">
                <section v-for="group in coming" :key="group.day">
                    <h3 class="mb-1.5 text-[13px] font-semibold text-fg-2">{{ formatDate(group.day, { dateStyle: 'full' }) }}</h3>
                    <div class="space-y-2">
                        <ItemCard v-for="item in group.items" :key="itemKey(item)" :item="item" :names="meta" />
                    </div>
                </section>
            </div>
        </template>
    </PageFrame>
</template>
