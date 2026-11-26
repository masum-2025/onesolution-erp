<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Archive, ArrowLeft, CheckCircle2, Copy, Pencil, Send, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import PriceListDialog from '../components/PriceListDialog.vue';
import { listTone, money, percent } from '../lib';

/**
 * One price list: who it is for, its dates, and each item's price waterfall
 * (list price → trade discount → dealer price, retail price and the dealer's
 * margin), with the next steps the person may take (send for approval,
 * approve or send back by someone else, archive, copy an active list for the
 * next price change). The server decides what is allowed ("can").
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const resource = useResource(() => ds.priceList(route.params.id));
const list = computed(() => resource.data.value?.data ?? null);
const can = computed(() => list.value?.can ?? {});
const busy = ref(null);
const editing = ref(false);

const STEP_ICONS = { submit: Send, approve: CheckCircle2, reject: Undo2, archive: Archive, copy: Copy };
const STEP_VARIANTS = { submit: 'primary', approve: 'primary', reject: 'secondary', archive: 'ghost', copy: 'secondary' };
const steps = computed(() => ['submit', 'approve', 'reject', 'copy', 'archive'].filter((step) => can.value[step]));
const forText = computed(() => {
    const row = list.value;
    if (!row) return '';
    if (row.for === 'dealer') return t('dealer_sales.lists.for_dealer', { name: row.dealer_name ?? '—' });
    if (row.for === 'group') return [row.tier_name, row.territory_name].filter(Boolean).join(' · ');
    return t('dealer_sales.lists.for_all');
});
const share = (part, whole) => (!whole ? 0 : Math.floor((part * 10000) / whole));
const lines = computed(() => (list.value?.lines ?? []).map((line) => ({
    ...line,
    discount_minor: line.list_price_minor - line.dealer_price_minor,
    discount_bp: share(line.list_price_minor - line.dealer_price_minor, line.list_price_minor),
    margin_minor: line.retail_price_minor === null ? null : line.retail_price_minor - line.dealer_price_minor,
    margin_bp: line.retail_price_minor === null ? null : share(line.retail_price_minor - line.dealer_price_minor, line.retail_price_minor),
})));

async function step(name) {
    const confirmed = await confirmAction({
        title: t(`dealer_sales.list_steps.${name}_title`, { name: list.value.name }),
        message: t(`dealer_sales.list_steps.${name}_text`),
        confirmLabel: t(`dealer_sales.list_steps.${name}`),
        ...(name === 'reject' ? { reason: 'required' } : name === 'archive' ? { reason: 'optional' } : {}),
        danger: name === 'archive',
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        const { data } = await ds.priceListStep(list.value.id, name, { base_version: list.value.version, ...(confirmed.reason ? { reason: confirmed.reason } : {}) });
        toast.success(t(`dealer_sales.list_steps.${name}_done`));
        if (name === 'copy') router.push({ name: 'dealer-sales-price-list', params: { id: data.id } });
        else resource.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
function saved() {
    editing.value = false;
    resource.reload();
}

const exported = computed(() => ({
    module: 'dealer_sales',
    page: 'dealer_sales.price_list',
    columns: [
        { key: 'sku', label: t('dealer_sales.fields.sku') },
        { key: 'item_name', label: t('dealer_sales.fields.item') },
        { key: 'list_price_minor', label: t('dealer_sales.fields.list_price'), value: (row) => money(row.list_price_minor, list.value?.currency) },
        { key: 'discount_bp', label: t('dealer_sales.fields.trade_discount'), value: (row) => percent(row.discount_bp) },
        { key: 'dealer_price_minor', label: t('dealer_sales.fields.dealer_price'), value: (row) => money(row.dealer_price_minor, list.value?.currency) },
        { key: 'retail_price_minor', label: t('dealer_sales.fields.retail_price'), value: (row) => money(row.retail_price_minor, list.value?.currency) },
        { key: 'margin_bp', label: t('dealer_sales.fields.margin'), value: (row) => percent(row.margin_bp) },
    ],
    rows: lines.value,
}));
</script>

<template>
    <PageFrame guide="dealer_sales.guide.list" :title="list?.name ?? t('dealer_sales.list.title')" :description="list ? `${list.number} · ${forText}` : ''" width="xl" :resource="resource" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'dealer-sales-price-lists' }">{{ t('dealer_sales.lists.title') }}</AppButton>
            <AppButton v-if="can.edit" variant="secondary" :icon="Pencil" @click="editing = true">{{ t('dealer_sales.common.edit') }}</AppButton>
        </template>

        <template v-if="list">
            <section class="card mb-5 p-5">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="listTone(list.status)" dot>{{ t(`dealer_sales.list_status.${list.status}`) }}</AppBadge>
                    <span class="text-[12.5px] text-muted">{{ list.currency }}</span>
                </div>
                <p v-if="list.status_reason && list.status === 'rejected'" class="mb-3 rounded-md bg-bad-soft px-3 py-2 text-[13px]">{{ t('dealer_sales.list.sent_back', { reason: list.status_reason }) }}</p>
                <p v-else-if="list.status_reason && list.status === 'archived'" class="mb-3 rounded-md bg-surface-2 px-3 py-2 text-[13px]">{{ t('dealer_sales.list.archived_because', { reason: list.status_reason }) }}</p>
                <p v-if="list.status === 'pending' && !can.approve" class="mb-3 rounded-md bg-warn-soft px-3 py-2 text-[13px]">{{ t('dealer_sales.list.waiting') }}</p>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-3">
                    <div><dt class="text-muted">{{ t('dealer_sales.fields.for') }}</dt><dd>{{ forText }}</dd></div>
                    <div><dt class="text-muted">{{ t('dealer_sales.fields.starts_on') }}</dt><dd>{{ formatDate(list.starts_on) }}</dd></div>
                    <div><dt class="text-muted">{{ t('dealer_sales.fields.ends_on') }}</dt><dd>{{ list.ends_on ? formatDate(list.ends_on) : t('dealer_sales.list.no_end') }}</dd></div>
                    <div v-if="list.created_by"><dt class="text-muted">{{ t('dealer_sales.fields.created_by') }}</dt><dd>{{ list.created_by }}</dd></div>
                    <div v-if="list.submitted_by"><dt class="text-muted">{{ t('dealer_sales.fields.submitted_by') }}</dt><dd>{{ list.submitted_by }}</dd></div>
                    <div v-if="list.approved_by"><dt class="text-muted">{{ t('dealer_sales.fields.approved_by') }}</dt><dd>{{ list.approved_by }} · {{ formatDate(list.approved_at) }}</dd></div>
                    <div v-if="list.note" class="sm:col-span-3"><dt class="text-muted">{{ t('dealer_sales.fields.note') }}</dt><dd class="whitespace-pre-line">{{ list.note }}</dd></div>
                </dl>
                <div v-if="steps.length" class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4 print:hidden">
                    <AppButton v-for="name in steps" :key="name" :variant="STEP_VARIANTS[name]" :icon="STEP_ICONS[name]" :loading="busy === name" @click="step(name)">{{ t(`dealer_sales.list_steps.${name}`) }}</AppButton>
                </div>
            </section>

            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.list.waterfall') }}</h2>
                <p v-if="!lines.length" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.list.no_lines') }}</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-[13.5px]">
                        <thead class="bg-surface-2 text-[12.5px] text-muted">
                            <tr>
                                <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('dealer_sales.fields.item') }}</th>
                                <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.list_price') }}</th>
                                <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.trade_discount') }}</th>
                                <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.dealer_price') }}</th>
                                <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.retail_price') }}</th>
                                <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.margin') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="line in lines" :key="line.item_id">
                                <td class="px-4 py-2"><span class="block font-medium">{{ line.item_name }}</span><span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.sku }}</span></td>
                                <td class="px-4 py-2 text-end tabular-nums">{{ money(line.list_price_minor, list.currency) }}</td>
                                <td class="px-4 py-2 text-end tabular-nums">{{ money(line.discount_minor, list.currency) }}<span class="block text-[12px] text-muted">{{ percent(line.discount_bp) }}</span></td>
                                <td class="px-4 py-2 text-end font-medium tabular-nums">{{ money(line.dealer_price_minor, list.currency) }}</td>
                                <td class="px-4 py-2 text-end tabular-nums">{{ money(line.retail_price_minor, list.currency) }}</td>
                                <td class="px-4 py-2 text-end tabular-nums">{{ money(line.margin_minor, list.currency) }}<span v-if="line.margin_bp !== null" class="block text-[12px] text-muted">{{ percent(line.margin_bp) }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <PriceListDialog :open="editing" :api="ds" :list="list" @close="editing = false" @saved="saved" />
    </PageFrame>
</template>
