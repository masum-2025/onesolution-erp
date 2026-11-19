<script setup>
import { computed } from 'vue';
import { AlarmClock, CalendarClock, ClipboardList, PackageX, Timer } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { planningApi } from '../api';
import { day, statusTone } from '../lib';

/**
 * Production planning at a glance for the unit and below: plans late or
 * tight for shipping, orders still to plan, and orders short of material.
 */
const pp = planningApi(currentOrganization().id);
const late = useResource(() => pp.late());
const unplanned = useResource(() => pp.unplanned());
const mrp = useResource(() => pp.mrp());
const lateRows = computed(() => late.data.value?.data ?? []);
const lateCount = computed(() => lateRows.value.filter((row) => row.ship_state === 'late').length);
const tightCount = computed(() => lateRows.value.length - lateCount.value);
const unplannedCount = computed(() => (unplanned.data.value?.data ?? []).length);
const shortCount = computed(() => (mrp.data.value?.data?.orders ?? []).filter((row) => row.short).length);
</script>

<template>
    <PageFrame guide="production_planning.guide.home" :guide-settings="{ name: 'module-settings', params: { module: 'production_planning' } }" :title="t('production_planning.home.title')" :description="t('production_planning.home.text')" width="xl" :resource="late">
        <template #actions>
            <div class="flex flex-wrap gap-2">
                <AppButton variant="primary" :icon="CalendarClock" :to="{ name: 'production-planning-board' }">{{ t('production_planning.board.title') }}</AppButton>
                <AppButton variant="secondary" :icon="ClipboardList" :to="{ name: 'production-planning-plans' }">{{ t('production_planning.plans.title') }}</AppButton>
                <AppButton variant="secondary" :icon="PackageX" :to="{ name: 'production-planning-materials' }">{{ t('production_planning.materials.title') }}</AppButton>
            </div>
        </template>

        <div class="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-4">
            <RouterLink :to="{ name: 'production-planning-plans', query: { late: 1 } }" class="card p-5 hover:bg-surface-2" :class="lateCount ? 'ring-1 ring-bad' : ''">
                <p class="flex items-center gap-2 text-[13px] text-muted"><AlarmClock class="size-4" aria-hidden="true" />{{ t('production_planning.home.late') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold" :class="lateCount ? 'text-bad' : ''">{{ lateCount }}</p>
            </RouterLink>
            <RouterLink :to="{ name: 'production-planning-plans', query: { late: 1 } }" class="card p-5 hover:bg-surface-2">
                <p class="flex items-center gap-2 text-[13px] text-muted"><Timer class="size-4" aria-hidden="true" />{{ t('production_planning.home.tight') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ tightCount }}</p>
            </RouterLink>
            <RouterLink :to="{ name: 'production-planning-plans', query: { view: 'unplanned' } }" class="card p-5 hover:bg-surface-2">
                <p class="flex items-center gap-2 text-[13px] text-muted"><ClipboardList class="size-4" aria-hidden="true" />{{ t('production_planning.home.unplanned') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ unplannedCount }}</p>
            </RouterLink>
            <RouterLink :to="{ name: 'production-planning-materials' }" class="card p-5 hover:bg-surface-2" :class="shortCount ? 'ring-1 ring-warn' : ''">
                <p class="flex items-center gap-2 text-[13px] text-muted"><PackageX class="size-4" aria-hidden="true" />{{ t('production_planning.home.short') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ shortCount }}</p>
            </RouterLink>
        </div>

        <section class="card">
            <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('production_planning.home.late_title') }}</h2>
            <p v-if="!lateRows.length" class="px-5 py-4 text-[13px] text-muted">{{ t('production_planning.home.nothing_late') }}</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="row in lateRows.slice(0, 12)" :key="row.id">
                    <RouterLink :to="{ name: 'production-planning-plan', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.order_number }} · {{ row.style_code }} · {{ row.line_code }}</span>
                            <span class="block text-[12.5px] text-muted">
                                <span class="font-mono" dir="ltr">{{ row.number }}</span>
                                · {{ t('production_planning.plans.ends', { date: day(row.end_on) }) }} · {{ t('production_planning.plans.ships', { date: day(row.ship_on) }) }}
                            </span>
                        </span>
                        <AppBadge :tone="statusTone(row.ship_state)" dot>{{ t(`production_planning.ship_state.${row.ship_state}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
