<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Lock, Pencil } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import BudgetDialog from '../components/BudgetDialog.vue';
import { budgetTone, money, percent, schemeTone, usedTone } from '../lib';

/**
 * One trade budget: the amount, what its schemes have cost (discount, free
 * goods, cash-back) and what is left, with each scheme that spends from it.
 * Someone with trade_schemes.budget changes or closes an open budget; a
 * closed budget takes no new scheme and stays for reports.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const resource = useResource(() => ts.budget(route.params.id));
const budget = computed(() => resource.data.value?.data ?? null);
const allowed = computed(() => budget.value?.can ?? {});
const coverText = computed(() => budget.value ? [budget.value.territory_name ?? t('trade_schemes.budget_form.all_territories'), budget.value.category_name ?? t('trade_schemes.budget_form.all_categories')].join(' · ') : '');
const tone = computed(() => usedTone(budget.value?.used_bp ?? 0));

const busy = ref(false);
async function close() {
    const row = budget.value;
    const confirmed = await confirmAction({
        title: t('trade_schemes.budget.close_title', { name: row.name }),
        message: t('trade_schemes.budget.close_text'),
        confirmLabel: t('trade_schemes.budget.close'),
        danger: true,
    });
    if (!confirmed) return;
    busy.value = true;
    try {
        await ts.closeBudget(row.id, { base_version: row.version });
        toast.success(t('trade_schemes.budget.closed'));
        resource.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
const editing = ref(false);
function saved() {
    editing.value = false;
    resource.reload();
}

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.budget',
    columns: [
        { key: 'number', label: t('trade_schemes.fields.number') },
        { key: 'name', label: t('trade_schemes.fields.name') },
        { key: 'kind', label: t('trade_schemes.fields.kind'), value: (row) => t(`trade_schemes.kinds.${row.kind}`) },
        { key: 'status', label: t('trade_schemes.fields.status'), value: (row) => t(`trade_schemes.scheme_status.${row.status}`) },
        { key: 'spent_minor', label: t('trade_schemes.fields.spent'), value: (row) => money(row.spent_minor, budget.value?.currency) },
    ],
    rows: budget.value?.schemes ?? [],
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.budget" :title="budget?.name ?? t('trade_schemes.budget.title')" :description="coverText" width="xl" :resource="resource" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'trade-schemes-budgets' }">{{ t('trade_schemes.budgets.title') }}</AppButton>
            <AppButton v-if="allowed.edit" variant="secondary" :icon="Pencil" @click="editing = true">{{ t('trade_schemes.common.edit') }}</AppButton>
            <AppButton v-if="allowed.close" variant="danger-soft" :icon="Lock" :loading="busy" @click="close">{{ t('trade_schemes.budget.close') }}</AppButton>
        </template>

        <template v-if="budget">
            <section class="card mb-5 p-5">
                <div class="mb-4 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="budgetTone(budget.status)" dot>{{ t(`trade_schemes.budget_status.${budget.status}`) }}</AppBadge>
                    <span class="text-[12.5px] text-muted">{{ formatDate(budget.starts_on) }} – {{ formatDate(budget.ends_on) }}</span>
                </div>
                <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div><dt class="text-[12.5px] text-muted">{{ t('trade_schemes.fields.amount') }}</dt><dd class="text-[20px] font-semibold tabular-nums">{{ money(budget.amount_minor, budget.currency) }}</dd></div>
                    <div><dt class="text-[12.5px] text-muted">{{ t('trade_schemes.fields.spent') }}</dt><dd class="text-[20px] font-semibold tabular-nums">{{ money(budget.spent_minor, budget.currency) }}</dd></div>
                    <div><dt class="text-[12.5px] text-muted">{{ t(budget.left_minor < 0 ? 'trade_schemes.fields.over' : 'trade_schemes.fields.left') }}</dt>
                        <dd class="text-[20px] font-semibold tabular-nums" :class="budget.left_minor < 0 ? 'text-bad' : ''">{{ money(Math.abs(budget.left_minor), budget.currency) }}</dd></div>
                </dl>
                <div class="mt-4 flex items-center gap-3">
                    <span class="block h-2 flex-1 overflow-hidden rounded-full bg-surface-2" role="img" :aria-label="t('trade_schemes.budgets.used_aria', { pct: percent(budget.used_bp) })">
                        <span class="block h-full rounded-full" :class="{ ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-bad' }[tone]" :style="{ inlineSize: `${Math.min(100, budget.used_bp / 100)}%` }" />
                    </span>
                    <AppBadge :tone="tone">{{ percent(budget.used_bp) }}</AppBadge>
                </div>
                <p v-if="budget.note" class="mt-4 whitespace-pre-line text-[13.5px]">{{ budget.note }}</p>
            </section>

            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('trade_schemes.budget.schemes') }}</h2>
                <p v-if="!budget.schemes.length" class="px-5 py-4 text-[13px] text-muted">{{ t('trade_schemes.budget.no_schemes') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in budget.schemes" :key="row.id">
                        <RouterLink :to="{ name: 'trade-schemes-scheme', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ row.name }}</span>
                                <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t(`trade_schemes.kinds.${row.kind}`) }} · {{ formatDate(row.starts_on) }} – {{ formatDate(row.ends_on) }}</span>
                                <span v-if="Object.keys(row.spent_by_kind ?? {}).length" class="block text-[12px] text-muted">
                                    <template v-for="(amount, kind, index) in row.spent_by_kind" :key="kind">{{ index ? ' · ' : '' }}{{ t(`trade_schemes.spent_kinds.${kind}`) }} {{ money(amount, budget.currency) }}</template>
                                </span>
                            </span>
                            <span class="font-medium tabular-nums">{{ money(row.spent_minor, budget.currency) }}</span>
                            <AppBadge :tone="schemeTone(row.status)" dot>{{ t(`trade_schemes.scheme_status.${row.status}`) }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>

        <BudgetDialog :open="editing" :api="ts" :budget="budget" @close="editing = false" @saved="saved" />
    </PageFrame>
</template>
