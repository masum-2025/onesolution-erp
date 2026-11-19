<script setup>
import { computed } from 'vue';
import { AlarmClock, Calculator, Layers, Ruler, Shirt, Stamp } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { productDevApi } from '../api';
import { day, statusTone } from '../lib';

/**
 * Product development at a glance for the unit and below: samples late or
 * due this week (late first), samples with the buyer, and cost sheets
 * waiting for approval (for who costs or approves).
 */
const dev = productDevApi(currentOrganization().id);
const seesCosts = can('product_dev.cost') || can('product_dev.approve');
const due = useResource(() => dev.due());
const sent = useResource(() => dev.samples({ status: 'sent' }));
const waiting = useResource(() => (seesCosts ? dev.costSheets({ status: 'submitted' }) : Promise.resolve({ data: [] })));
const dueRows = computed(() => due.data.value?.data ?? []);
const late = computed(() => dueRows.value.filter((row) => row.state === 'late'));
const sentCount = computed(() => (sent.data.value?.data ?? []).length);
const waitingCount = computed(() => (waiting.data.value?.data ?? []).length);
</script>

<template>
    <PageFrame guide="product_dev.guide.home" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }" :title="t('product_dev.home.title')" :description="t('product_dev.home.text')" width="xl" :resource="due">
        <template #actions>
            <div class="flex flex-wrap gap-2">
                <AppButton variant="primary" :icon="Shirt" :to="{ name: 'product-dev-samples' }">{{ t('product_dev.samples.title') }}</AppButton>
                <AppButton variant="secondary" :icon="Ruler" :to="{ name: 'product-dev-styles' }">{{ t('product_dev.styles.title') }}</AppButton>
                <AppButton v-if="seesCosts" variant="secondary" :icon="Calculator" :to="{ name: 'product-dev-cost-sheets' }">{{ t('product_dev.sheets.title') }}</AppButton>
            </div>
        </template>

        <div class="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-3">
            <RouterLink :to="{ name: 'product-dev-samples', query: { due: 1 } }" class="card p-5 hover:bg-surface-2" :class="late.length ? 'ring-1 ring-bad' : ''">
                <p class="flex items-center gap-2 text-[13px] text-muted"><AlarmClock class="size-4" aria-hidden="true" />{{ t('product_dev.home.late') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold" :class="late.length ? 'text-bad' : ''">{{ late.length }}</p>
            </RouterLink>
            <RouterLink :to="{ name: 'product-dev-samples', query: { status: 'sent' } }" class="card p-5 hover:bg-surface-2">
                <p class="flex items-center gap-2 text-[13px] text-muted"><Layers class="size-4" aria-hidden="true" />{{ t('product_dev.home.with_buyer') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ sentCount }}</p>
            </RouterLink>
            <RouterLink v-if="seesCosts" :to="{ name: 'product-dev-cost-sheets', query: { status: 'submitted' } }" class="card p-5 hover:bg-surface-2">
                <p class="flex items-center gap-2 text-[13px] text-muted"><Stamp class="size-4" aria-hidden="true" />{{ t('product_dev.home.to_approve') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ waitingCount }}</p>
            </RouterLink>
        </div>

        <section class="card">
            <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('product_dev.home.due_title') }}</h2>
            <p v-if="!dueRows.length" class="px-5 py-4 text-[13px] text-muted">{{ t('product_dev.home.nothing_due') }}</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="row in dueRows.slice(0, 12)" :key="row.id">
                    <RouterLink :to="{ name: 'product-dev-sample', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.style_code }} · {{ row.sample_type }}<template v-if="row.variant"> · {{ row.variant }}</template></span>
                            <span class="block text-[12.5px] text-muted">
                                <span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('product_dev.samples.round', { n: row.round }) }}
                                · {{ t('product_dev.samples.due', { date: day(row.due_on) }) }}<template v-if="row.owner"> · {{ row.owner }}</template>
                            </span>
                        </span>
                        <AppBadge :tone="statusTone(row.state)" dot>{{ t(`product_dev.state.${row.state}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
