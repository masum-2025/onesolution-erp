<script setup>
import { computed } from 'vue';
import { Clock, MapPin, Pencil } from 'lucide-vue-next';
import { AppBadge, AppButton } from '@/ui';
import { formatDate, formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { itemTone } from '../lib';

/**
 * One item of the calendar: what it is (event, students' holiday, staff day
 * off, exam), its days and time, place, who it is for and the classes, a
 * picture. An event the person may change has a "Change" button.
 */
const props = defineProps({
    item: { type: Object, required: true },
    names: { type: Object, default: () => ({}) },
    showAudience: Boolean,
});
const emit = defineEmits(['edit']);
const title = computed(() => {
    if (props.item.source !== 'exam') return textIn(props.item.title);
    const subject = props.names.subjects?.[props.item.subject_id];
    return [textIn(props.item.title), subject ? [subject.code, textIn(subject.name)].filter(Boolean).join(' ') : null].filter(Boolean).join(': ');
});
const days = computed(() => (props.item.ends_on && props.item.ends_on !== props.item.starts_on
    ? t('calendar.item.days', { from: formatDate(props.item.starts_on), to: formatDate(props.item.ends_on) })
    : formatDate(props.item.starts_on)));
const time = computed(() => {
    if (!props.item.starts_at) return '';
    if (props.item.ends_at) return `${props.item.starts_at}–${props.item.ends_at}`;
    return props.item.minutes ? t('calendar.item.at_for', { at: props.item.starts_at, minutes: formatNumber(props.item.minutes) }) : props.item.starts_at;
});
const classes = computed(() => (props.item.level_ids ?? []).map((id) => textIn(props.names.levels?.[id]?.name)).filter(Boolean).join(', '));
const level = computed(() => (props.item.level_id ? textIn(props.names.levels?.[props.item.level_id]?.name) : ''));
const sourceLabel = computed(() => (props.item.source === 'event' ? t(`calendar.kinds.${props.item.kind}`) : t(`calendar.sources.${props.item.source}`)));
</script>

<template>
    <article class="flex gap-3 rounded-xl border border-line p-3">
        <img v-if="item.picture_url" :src="item.picture_url" alt="" class="size-16 shrink-0 rounded-lg object-cover" loading="lazy" />
        <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <h3 class="min-w-0 text-[14px] font-semibold text-fg">{{ title }}</h3>
                <AppBadge :tone="itemTone(item)">{{ sourceLabel }}</AppBadge>
            </div>
            <p class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[12.5px] text-fg-2">
                <span class="tabular">{{ days }}</span>
                <span v-if="time" class="inline-flex items-center gap-1 tabular"><Clock class="size-3.5" aria-hidden="true" />{{ time }}</span>
                <span v-if="item.place" class="inline-flex items-center gap-1"><MapPin class="size-3.5" aria-hidden="true" />{{ item.place }}</span>
                <span v-if="level">{{ level }}</span>
            </p>
            <p v-if="textIn(item.description)" class="mt-1 whitespace-pre-line text-[13px] text-fg-2">{{ textIn(item.description) }}</p>
            <p v-if="showAudience && item.source === 'event'" class="mt-1 text-[12px] text-muted">
                {{ t(`calendar.audiences.${item.audience}`) }}<template v-if="classes"> · {{ classes }}</template><template v-if="item.show_on_website"> · {{ t('calendar.item.on_website') }}</template>
            </p>
            <p v-else-if="item.source === 'school_holiday' && classes" class="mt-1 text-[12px] text-muted">{{ t('calendar.item.only_classes', { classes }) }}</p>
        </div>
        <AppButton v-if="item.may_change" class="shrink-0 print:hidden" size="icon-sm" variant="ghost" :icon="Pencil" :aria-label="t('calendar.actions.edit')" @click="emit('edit', item)" />
    </article>
</template>
