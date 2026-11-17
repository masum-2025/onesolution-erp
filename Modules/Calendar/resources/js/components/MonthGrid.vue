<script setup>
import { computed } from 'vue';
import { i18n, t } from '@/lib/i18n';
import { formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { extraDates, itemKey, itemTone, itemsOn, monthGrid, toDate, weekOrder } from '../lib';

/**
 * A month as a grid of weeks: each day with its number, the extra dates the
 * rule asks for (Bangla, Hijri) and up to three items as coloured lines
 * (a dot on phones). Picking a day emits pick(day); the page lists its items.
 */
const props = defineProps({
    month: { type: String, required: true }, // any day of the month
    items: { type: Array, default: () => [] },
    weekStart: { type: String, default: 'sat' },
    extras: { type: Array, default: () => [] },
    today: { type: String, default: '' },
    selected: { type: String, default: '' },
    titleOf: { type: Function, required: true },
});
const emit = defineEmits(['pick']);
const weeks = computed(() => monthGrid(props.month, props.weekStart));
const names = computed(() => {
    const format = new Intl.DateTimeFormat(i18n.locale === 'bn' ? 'bn-BD' : i18n.locale, { weekday: 'short', timeZone: 'UTC' });
    // 2026-03-01 is a Sunday: index 0..6 are Sunday..Saturday.
    return weekOrder(props.weekStart).map((index) => format.format(toDate(`2026-03-0${index + 1}`)));
});
const DOTS = { ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-bad', brand: 'bg-brand', neutral: 'bg-fg-2' };
const LINES = { ok: 'bg-ok-soft text-ok', warn: 'bg-warn-soft text-warn', bad: 'bg-bad-soft text-bad', brand: 'bg-brand-soft text-brand-text', neutral: 'bg-subtle text-fg-2' };
const dayItems = (iso) => itemsOn(props.items, iso);
const dayLabel = (iso) => {
    const list = dayItems(iso);
    return [new Intl.DateTimeFormat(i18n.locale === 'bn' ? 'bn-BD' : i18n.locale, { dateStyle: 'full', timeZone: 'UTC' }).format(toDate(iso)),
        list.length ? t('calendar.month.n_items', { n: formatNumber(list.length) }) : ''].filter(Boolean).join(', ');
};
</script>

<template>
    <div class="card overflow-hidden">
        <div class="grid grid-cols-7 border-b border-line bg-subtle text-center text-[12px] font-medium text-muted">
            <div v-for="name in names" :key="name" class="py-2">{{ name }}</div>
        </div>
        <div v-for="(week, index) in weeks" :key="index" class="grid grid-cols-7 border-b border-line last:border-b-0">
            <button
                v-for="day in week"
                :key="day.iso"
                type="button"
                class="min-h-[4.25rem] border-e border-line p-1 text-start align-top transition last:border-e-0 hover:bg-subtle/70 focus-visible:outline-2 focus-visible:outline-brand sm:min-h-[6.5rem] sm:p-1.5"
                :class="[day.inMonth ? '' : 'bg-subtle/40 text-muted', selected === day.iso ? 'ring-2 ring-inset ring-brand' : '']"
                :aria-label="dayLabel(day.iso)"
                :aria-pressed="selected === day.iso"
                @click="emit('pick', day.iso)"
            >
                <span
                    class="inline-flex size-6 items-center justify-center rounded-full text-[12.5px] font-semibold tabular"
                    :class="day.iso === today ? 'bg-brand text-white' : dayItems(day.iso).some((item) => item.source === 'school_holiday') ? 'text-bad' : 'text-fg'"
                >{{ formatNumber(Number(day.iso.slice(8))) }}</span>
                <span v-for="extra in extraDates(day.iso, extras, i18n.locale)" :key="extra" class="hidden truncate text-[10.5px] leading-tight text-muted sm:block">{{ extra }}</span>
                <!-- Phones: a dot per item. -->
                <span class="mt-1 flex flex-wrap gap-0.5 sm:hidden">
                    <span v-for="item in dayItems(day.iso).slice(0, 4)" :key="itemKey(item)" class="size-1.5 rounded-full" :class="DOTS[itemTone(item)]" />
                </span>
                <!-- Wider: up to three lines. -->
                <span class="mt-1 hidden space-y-0.5 sm:block">
                    <span v-for="item in dayItems(day.iso).slice(0, 3)" :key="itemKey(item)" class="block truncate rounded px-1 py-0.5 text-[11px] font-medium" :class="LINES[itemTone(item)]">
                        {{ textIn(titleOf(item)) || titleOf(item) }}
                    </span>
                    <span v-if="dayItems(day.iso).length > 3" class="block text-[11px] text-muted">{{ t('calendar.month.more', { n: formatNumber(dayItems(day.iso).length - 3) }) }}</span>
                </span>
            </button>
        </div>
    </div>
</template>
