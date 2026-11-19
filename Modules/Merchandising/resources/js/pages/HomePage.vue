<script setup>
import { computed } from 'vue';
import { AlarmClock, Briefcase, CalendarClock, FilePlus2, Inbox, Trophy } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { merchandisingApi } from '../api';
import { day, statusTone } from '../lib';

/**
 * Merchandising at a glance for the unit and below: inquiries waiting for a
 * price or an answer, orders won, and the TNA milestones late or due soon
 * (late first).
 */
const merchandising = merchandisingApi(currentOrganization().id);
const inquiries = useResource(() => merchandising.inquiries());
const due = useResource(() => merchandising.due());
const rows = computed(() => inquiries.data.value?.data ?? []);
const milestones = computed(() => due.data.value?.data ?? []);
const count = (status) => rows.value.filter((row) => row.status === status).length;
const late = computed(() => milestones.value.filter((row) => row.state === 'late'));
const nothing = computed(() => !rows.value.length && !milestones.value.length);
</script>

<template>
    <PageFrame guide="merchandising.guide.home" :guide-settings="{ name: 'module-settings', params: { module: 'merchandising' } }" :title="t('merchandising.home.title')" :description="t('merchandising.home.text')" width="xl" :resource="inquiries"
               :empty="{ when: nothing, icon: Briefcase, title: t('merchandising.home.empty'), text: t('merchandising.home.empty_text') }">
        <template #actions>
            <div class="flex flex-wrap gap-2">
                <AppButton v-if="can('merchandising.manage')" variant="primary" :icon="FilePlus2" :to="{ name: 'merchandising-inquiry-new' }">{{ t('merchandising.inquiries.new') }}</AppButton>
                <AppButton variant="secondary" :icon="CalendarClock" :to="{ name: 'merchandising-tna' }">{{ t('merchandising.tna.title') }}</AppButton>
            </div>
        </template>

        <div class="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-3">
            <RouterLink :to="{ name: 'merchandising-inquiries', query: { status: 'open' } }" class="card p-5 hover:bg-surface-2">
                <p class="flex items-center gap-2 text-[13px] text-muted"><Inbox class="size-4" aria-hidden="true" />{{ t('merchandising.home.to_price') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ count('open') }}</p>
            </RouterLink>
            <RouterLink :to="{ name: 'merchandising-inquiries', query: { status: 'quoted' } }" class="card p-5 hover:bg-surface-2">
                <p class="flex items-center gap-2 text-[13px] text-muted"><Trophy class="size-4" aria-hidden="true" />{{ t('merchandising.home.waiting_buyer') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ count('quoted') }}</p>
            </RouterLink>
            <RouterLink :to="{ name: 'merchandising-tna' }" class="card p-5 hover:bg-surface-2" :class="late.length ? 'ring-1 ring-bad' : ''">
                <p class="flex items-center gap-2 text-[13px] text-muted"><AlarmClock class="size-4" aria-hidden="true" />{{ t('merchandising.home.late') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold" :class="late.length ? 'text-bad' : ''">{{ late.length }}</p>
            </RouterLink>
        </div>

        <section class="card">
            <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('merchandising.home.milestones') }}</h2>
            <p v-if="!milestones.length" class="px-5 py-4 text-[13px] text-muted">{{ t('merchandising.home.no_milestones') }}</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="row in milestones.slice(0, 10)" :key="row.id">
                    <RouterLink :to="{ name: 'merchandising-order', params: { id: row.factory_order_id } }" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}<template v-if="row.is_critical"> · {{ t('merchandising.tna.critical') }}</template></span>
                            <span class="block text-[12.5px] text-muted">{{ t('merchandising.tna.planned', { date: day(row.planned_on) }) }}<template v-if="row.owner"> · {{ row.owner }}</template></span>
                        </span>
                        <AppBadge :tone="statusTone(row.state)" dot>{{ t(`merchandising.state.${row.state}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
