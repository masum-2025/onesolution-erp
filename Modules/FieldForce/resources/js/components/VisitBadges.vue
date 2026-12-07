<script setup>
import { AppBadge } from '@/ui';
import { t } from '@/lib/i18n';
import { outcomeTone, visitFlags } from '../lib';

/** A visit's result and, when asked, the marks a supervisor looks at. */
defineProps({ visit: { type: Object, required: true }, flags: { type: Boolean, default: false } });
</script>

<template>
    <span class="flex flex-wrap items-center gap-1.5">
        <template v-if="flags">
            <AppBadge v-for="flag in visitFlags(visit)" :key="flag" tone="warn">{{ t(`field_force.flag.${flag}`) }}</AppBadge>
        </template>
        <AppBadge v-if="visit.waiting" tone="warn">{{ t('field_force.me.not_sent') }}</AppBadge>
        <AppBadge :tone="outcomeTone(visit.outcome)" :dot="!visit.outcome">{{ t(`field_force.outcome.${visit.outcome ?? 'running'}`) }}</AppBadge>
    </span>
</template>
