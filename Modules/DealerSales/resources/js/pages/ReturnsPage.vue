<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { CheckCircle2, ChevronDown, PackageX, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppTabs, ListPager, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import { RETURN_KINDS, money, qty, returnTone } from '../lib';

/**
 * Returns and damage claims of the unit and below: waiting for approval
 * first (the queue), or all; by kind. One opens in place with its items;
 * someone other than the person who asked approves it (a draft credit note
 * is made, returned goods go back in stock) or sends it back with a reason.
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const tab = ref(route.query.tab === 'all' ? 'all' : 'pending');
const kind = ref(route.query.kind ?? '');
const page = ref(Number(route.query.page) || 1);
const tabs = computed(() => [{ key: 'pending', label: t('dealer_sales.returns.pending_tab') }, { key: 'all', label: t('dealer_sales.returns.all_tab') }]);
const filters = () => ({ ...(tab.value === 'pending' ? { status: 'pending' } : {}), ...(kind.value ? { kind: kind.value } : {}) });
const list = useResource(() => ds.returns({ ...filters(), page: page.value }));
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
watch([tab, kind], () => { page.value = 1; reload(); });
function reload() {
    router.replace({ query: { ...(tab.value === 'all' ? { tab: 'all' } : {}), ...(kind.value ? { kind: kind.value } : {}), ...(page.value > 1 ? { page: page.value } : {}) } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}

// One return opened in place, with its items (from ?open= when coming from an order).
const opened = ref(null);
const detail = ref(null);
const busy = ref(null);
async function open(id) {
    if (opened.value === id) {
        opened.value = null;
        return;
    }
    opened.value = id;
    detail.value = null;
    try {
        detail.value = (await ds.salesReturn(id)).data;
    } catch (error) {
        toast.error(error.message);
        opened.value = null;
    }
}
if (route.query.open) {
    tab.value = 'all';
    open(String(route.query.open));
}

async function decide(name) {
    const row = detail.value;
    const confirmed = await confirmAction({
        title: t(`dealer_sales.return_steps.${name}_title`, { number: row.number }),
        message: t(`dealer_sales.return_steps.${name}_text_${row.kind}`, { amount: money(row.value_minor, row.currency), name: row.dealer_name ?? '—' }),
        confirmLabel: t(`dealer_sales.return_steps.${name}`),
        ...(name === 'reject' ? { reason: 'required' } : {}),
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        detail.value = (await ds.returnStep(row.id, name, { base_version: row.version, ...(confirmed.reason ? { reason: confirmed.reason } : {}) })).data;
        toast.success(t(`dealer_sales.return_steps.${name}_done`));
        list.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const exported = computed(() => ({
    module: 'dealer_sales',
    page: 'dealer_sales.returns',
    columns: [
        { key: 'number', label: t('dealer_sales.fields.number') },
        { key: 'created_at', label: t('dealer_sales.fields.asked_on'), value: (row) => formatDate(row.created_at) },
        { key: 'dealer_name', label: t('dealer_sales.fields.dealer') },
        { key: 'kind', label: t('dealer_sales.fields.return_kind'), value: (row) => t(`dealer_sales.return_kinds.${row.kind}`) },
        { key: 'reason', label: t('dealer_sales.fields.reason') },
        { key: 'value_minor', label: t('dealer_sales.fields.amount'), value: (row) => money(row.value_minor, row.currency) },
        { key: 'status', label: t('dealer_sales.fields.status'), value: (row) => t(`dealer_sales.return_status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="dealer_sales.guide.returns" :title="t('dealer_sales.returns.title')" :description="t('dealer_sales.returns.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: PackageX, title: t(tab === 'pending' ? 'dealer_sales.returns.none_waiting' : 'dealer_sales.returns.none'), text: t('dealer_sales.returns.none_text') }">
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
                <AppTabs v-model="tab" :tabs="tabs" :label="t('dealer_sales.returns.title')" class="flex-1" />
                <select v-model="kind" class="field-input w-auto" :aria-label="t('dealer_sales.fields.return_kind')">
                    <option value="">{{ t('dealer_sales.returns.any_kind') }}</option>
                    <option v-for="value in RETURN_KINDS" :key="value" :value="value">{{ t(`dealer_sales.return_kinds.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <button type="button" class="flex w-full flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-start hover:bg-surface-2" :aria-expanded="opened === row.id" @click="open(row.id)">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.dealer_name ?? '—' }} · {{ t(`dealer_sales.return_kinds.${row.kind}`) }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ formatDate(row.created_at) }}<template v-if="row.requested_by"> · {{ row.requested_by }}</template> · {{ row.reason }}</span>
                        </span>
                        <span class="text-[14px] font-medium tabular-nums">{{ money(row.value_minor, row.currency) }}</span>
                        <AppBadge :tone="returnTone(row.status)" dot>{{ t(`dealer_sales.return_status.${row.status}`) }}</AppBadge>
                        <ChevronDown class="size-4 text-muted transition-transform" :class="opened === row.id ? 'rotate-180' : ''" aria-hidden="true" />
                    </button>
                    <div v-if="opened === row.id" class="border-t border-line bg-surface-2 px-5 py-4 text-[13.5px]">
                        <p v-if="!detail" class="text-muted">{{ t('dealer_sales.common.loading') }}</p>
                        <template v-else>
                            <ul class="mb-3 space-y-1">
                                <li v-for="line in detail.lines" :key="line.id" class="flex flex-wrap gap-x-3">
                                    <span class="flex-1">{{ line.item_name }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.sku }}</span></span>
                                    <span class="tabular-nums">{{ qty(line.quantity_milli) }} × {{ money(line.unit_price_minor, detail.currency) }}</span>
                                    <span class="w-28 text-end font-medium tabular-nums">{{ money(line.amount_minor, detail.currency) }}</span>
                                </li>
                            </ul>
                            <p class="mb-2 text-[12.5px] text-muted">{{ t(`dealer_sales.return.${detail.kind}_hint`) }}</p>
                            <p v-if="detail.decision_note" class="mb-2 rounded-md bg-surface px-3 py-2">{{ t('dealer_sales.returns.decision', { note: detail.decision_note }) }}</p>
                            <p v-if="detail.decided_by" class="mb-2 text-[12.5px] text-muted">{{ t(`dealer_sales.returns.decided_${detail.status}`, { name: detail.decided_by, when: formatDate(detail.decided_at) }) }}</p>
                            <p v-if="detail.status === 'pending' && detail.can.reject && !detail.can.approve" class="mb-2 text-[12.5px] text-muted">{{ t('dealer_sales.returns.own_waiting') }}</p>
                            <div v-if="detail.can.approve || detail.can.reject" class="flex flex-wrap gap-2 print:hidden">
                                <AppButton v-if="detail.can.approve" variant="primary" :icon="CheckCircle2" :loading="busy === 'approve'" @click="decide('approve')">{{ t('dealer_sales.return_steps.approve') }}</AppButton>
                                <AppButton v-if="detail.can.reject" variant="secondary" :icon="Undo2" :loading="busy === 'reject'" @click="decide('reject')">{{ t('dealer_sales.return_steps.reject') }}</AppButton>
                            </div>
                        </template>
                    </div>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />
    </PageFrame>
</template>
