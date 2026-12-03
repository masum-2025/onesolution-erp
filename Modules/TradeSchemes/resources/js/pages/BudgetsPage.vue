<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Plus, Wallet } from 'lucide-vue-next';
import { AppBadge, AppButton, AppTabs, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import BudgetDialog from '../components/BudgetDialog.vue';
import { budgetTone, money, percent, usedTone } from '../lib';

/**
 * Trade budgets of the unit and below, open ones first (or closed): each
 * with its territory and category, its days, and a bar of how much the
 * schemes spending from it have cost against the amount (the colour always
 * comes with the percent and the money left).
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayManage = can('trade_schemes.budget');
const tab = ref(route.query.tab === 'closed' ? 'closed' : 'active');
const page = ref(Number(route.query.page) || 1);
const tabs = computed(() => [{ key: 'active', label: t('trade_schemes.budgets.active_tab') }, { key: 'closed', label: t('trade_schemes.budgets.closed_tab') }]);
const list = useResource(() => ts.budgets({ status: tab.value, page: page.value }));
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
watch(tab, () => { page.value = 1; reload(); });
function reload() {
    router.replace({ query: { ...(tab.value === 'closed' ? { tab: 'closed' } : {}), ...(page.value > 1 ? { page: page.value } : {}) } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}
const coverText = (row) => [row.territory_name ?? t('trade_schemes.budget_form.all_territories'), row.category_name ?? t('trade_schemes.budget_form.all_categories')].join(' · ');
const barWidth = (bp) => `${Math.min(100, bp / 100)}%`;

const creating = ref(false);
function saved(data) {
    creating.value = false;
    router.push({ name: 'trade-schemes-budget', params: { id: data.id } });
}

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.budgets',
    columns: [
        { key: 'name', label: t('trade_schemes.fields.name') },
        { key: 'cover', label: t('trade_schemes.budgets.covers'), value: coverText },
        { key: 'starts_on', label: t('trade_schemes.fields.starts_on'), value: (row) => formatDate(row.starts_on) },
        { key: 'ends_on', label: t('trade_schemes.fields.ends_on'), value: (row) => formatDate(row.ends_on) },
        { key: 'amount_minor', label: t('trade_schemes.fields.amount'), value: (row) => money(row.amount_minor, row.currency) },
        { key: 'spent_minor', label: t('trade_schemes.fields.spent'), value: (row) => money(row.spent_minor, row.currency) },
        { key: 'left_minor', label: t('trade_schemes.fields.left'), value: (row) => money(row.left_minor, row.currency) },
        { key: 'used_bp', label: t('trade_schemes.fields.used'), value: (row) => percent(row.used_bp) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.budgets" :title="t('trade_schemes.budgets.title')" :description="t('trade_schemes.budgets.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Wallet, title: t(tab === 'active' ? 'trade_schemes.budgets.none' : 'trade_schemes.budgets.none_closed'), text: t('trade_schemes.budgets.none_text') }">
        <template #actions>
            <AppButton v-if="mayManage" variant="primary" :icon="Plus" @click="creating = true">{{ t('trade_schemes.budgets.new') }}</AppButton>
        </template>
        <template #top>
            <AppTabs v-model="tab" :tabs="tabs" :label="t('trade_schemes.budgets.title')" class="mb-4 print:hidden" />
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'trade-schemes-budget', params: { id: row.id } }" class="block px-5 py-3 hover:bg-surface-2">
                        <span class="flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ row.name }}</span>
                                <span class="block text-[12.5px] text-muted">{{ coverText(row) }} · {{ formatDate(row.starts_on) }} – {{ formatDate(row.ends_on) }}</span>
                            </span>
                            <span class="text-end text-[13px]">
                                <span class="block font-medium tabular-nums">{{ money(row.spent_minor, row.currency) }} / {{ money(row.amount_minor, row.currency) }}</span>
                                <span class="block text-[12px] text-muted">{{ t(row.left_minor < 0 ? 'trade_schemes.budgets.over' : 'trade_schemes.budgets.left', { left: money(Math.abs(row.left_minor), row.currency) }) }}</span>
                            </span>
                            <AppBadge :tone="row.status === 'active' ? usedTone(row.used_bp) : budgetTone(row.status)" dot>{{ row.status === 'active' ? percent(row.used_bp) : t(`trade_schemes.budget_status.${row.status}`) }}</AppBadge>
                        </span>
                        <span class="mt-2 block h-1.5 overflow-hidden rounded-full bg-surface-2" role="img" :aria-label="t('trade_schemes.budgets.used_aria', { pct: percent(row.used_bp) })">
                            <span class="block h-full rounded-full" :class="{ ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-bad' }[usedTone(row.used_bp)]" :style="{ inlineSize: barWidth(row.used_bp) }" />
                        </span>
                    </RouterLink>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />
        <BudgetDialog :open="creating" :api="ts" @close="creating = false" @saved="saved" />
    </PageFrame>
</template>
