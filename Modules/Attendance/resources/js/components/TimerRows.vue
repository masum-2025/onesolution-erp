<script setup>
import AppBadge from '@/components/AppBadge.vue';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { durationParts, timerTone } from '../lib';

/** Timers one under the other: from, to, the break and the time that counted. */
defineProps({ timers: { type: Array, required: true } });

const time = (iso) => (iso ? formatDate(iso, { timeStyle: 'short' }) : '—');
const duration = (minutes) => t('attendance.duration', durationParts(minutes));
</script>

<template>
    <ul class="divide-y divide-line rounded-xl border border-line text-start text-[13px]">
        <li v-for="timer in timers" :key="timer.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2">
            <span class="tabular font-medium" :class="timer.status === 'rejected' ? 'text-muted line-through' : ''">{{ time(timer.started_at) }} – {{ timer.status === 'held' ? '—' : time(timer.ended_at) }}</span>
            <span v-if="timer.break_seconds >= 60" class="text-[12px] text-muted">{{ t('attendance.timer.break_of', { time: duration(Math.floor(timer.break_seconds / 60)) }) }}</span>
            <span v-if="timer.place" class="min-w-0 truncate text-[12px] text-muted">{{ t('attendance.timers.at_place', { place: timer.place.name, metres: formatNumber(timer.place.distance_m) }) }}</span>
            <span class="flex-1"></span>
            <span v-if="timer.status === 'done'" class="tabular">{{ duration(timer.worked_minutes) }}</span>
            <AppBadge v-else :tone="timerTone(timer.status)">{{ t(`attendance.timer.status.${timer.status}`) }}</AppBadge>
        </li>
    </ul>
</template>
