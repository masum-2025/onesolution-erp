<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { AlertTriangle, ArrowLeft, Ban, CheckCircle2, PackageX, Pencil, Send, ShieldCheck, Truck, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import DeliverDialog from '../components/DeliverDialog.vue';
import OrderDialog from '../components/OrderDialog.vue';
import ReturnDialog from '../components/ReturnDialog.vue';
import { money, orderTone, qty, returnTone } from '../lib';

/**
 * One primary order: dealer, warehouse, items with price and what is
 * delivered and still owed; while it is a draft the credit check it would
 * meet; its next steps (send, approve over the limit or send back by someone
 * else, cancel with a reason); deliveries with their draft or posted invoice;
 * and returns and damage claims asked for against them. The server decides
 * what is allowed ("can").
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const resource = useResource(() => ds.order(route.params.id));
const lookups = useResource(() => ds.lookups());
const order = computed(() => resource.data.value?.data ?? null);
const can = computed(() => order.value?.can ?? {});
const credit = computed(() => order.value?.credit ?? null);
const busy = ref(null);
const editing = ref(false);
const delivering = ref(false);
const returning = ref(null);

const STEP_ICONS = { submit: Send, approve: CheckCircle2, reject: Undo2, cancel: Ban };
const STEP_VARIANTS = { submit: 'primary', approve: 'primary', reject: 'secondary', cancel: 'ghost' };
const steps = computed(() => ['submit', 'approve', 'reject', 'cancel'].filter((step) => can.value[step]));

async function step(name) {
    const needsReason = name === 'reject' || (name === 'cancel' && order.value.status !== 'draft');
    const confirmed = await confirmAction({
        title: t(`dealer_sales.order_steps.${name}_title`, { number: order.value.number }),
        message: t(`dealer_sales.order_steps.${name}_text`),
        confirmLabel: t(`dealer_sales.order_steps.${name}`),
        ...(needsReason ? { reason: 'required' } : {}),
        danger: name === 'cancel',
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        const { data } = await ds.orderStep(order.value.id, name, { base_version: order.value.version, ...(confirmed.reason ? { reason: confirmed.reason } : {}) });
        resource.data.value = { data };
        toast.success(t(name === 'submit' && data.status === 'pending_approval' ? 'dealer_sales.order_steps.submit_waits' : `dealer_sales.order_steps.${name}_done`));
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
function saved(data) {
    editing.value = false;
    delivering.value = false;
    resource.data.value = { data };
}
function returned() {
    returning.value = null;
    resource.reload();
}

const delivered = computed(() => (order.value?.lines ?? []).some((line) => line.delivered_milli > 0));
const exported = computed(() => ({
    module: 'dealer_sales',
    page: 'dealer_sales.order',
    columns: [
        { key: 'sku', label: t('dealer_sales.fields.sku') },
        { key: 'item_name', label: t('dealer_sales.fields.item') },
        { key: 'quantity_milli', label: t('dealer_sales.fields.quantity'), value: (row) => qty(row.quantity_milli) },
        { key: 'unit_price_minor', label: t('dealer_sales.fields.net_price'), value: (row) => money(row.unit_price_minor, order.value?.currency) },
        { key: 'amount_minor', label: t('dealer_sales.fields.amount'), value: (row) => money(row.amount_minor, order.value?.currency) },
        { key: 'delivered_milli', label: t('dealer_sales.fields.delivered'), value: (row) => qty(row.delivered_milli) },
    ],
    rows: order.value?.lines ?? [],
}));
</script>

<template>
    <PageFrame guide="dealer_sales.guide.order" :title="order ? t('dealer_sales.order.title_of', { number: order.number }) : t('dealer_sales.order.title')" :description="order ? `${order.dealer_name ?? '—'} · ${formatDate(order.order_on)}` : ''" width="xl" :resource="resource" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'dealer-sales-orders' }">{{ t('dealer_sales.orders.title') }}</AppButton>
            <AppButton v-if="can.edit" variant="secondary" :icon="Pencil" @click="editing = true">{{ t('dealer_sales.common.edit') }}</AppButton>
            <AppButton v-if="can.deliver" variant="primary" :icon="Truck" @click="delivering = true">{{ t('dealer_sales.deliver.open') }}</AppButton>
        </template>

        <template v-if="order">
            <section class="card mb-5 p-5">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="orderTone(order.status)" dot>{{ t(`dealer_sales.order_status.${order.status}`) }}</AppBadge>
                    <span class="text-[15px] font-semibold tabular-nums">{{ money(order.total_minor, order.currency) }}</span>
                </div>
                <p v-if="order.status_reason && order.status === 'rejected'" class="mb-3 rounded-md bg-bad-soft px-3 py-2 text-[13px]">{{ t('dealer_sales.list.sent_back', { reason: order.status_reason }) }}</p>
                <p v-else-if="order.status_reason && order.status === 'cancelled'" class="mb-3 rounded-md bg-surface-2 px-3 py-2 text-[13px]">{{ t('dealer_sales.order.cancelled_because', { reason: order.status_reason }) }}</p>
                <p v-if="order.status === 'pending_approval'" class="mb-3 flex items-start gap-2 rounded-md bg-warn-soft px-3 py-2 text-[13px]">
                    <AlertTriangle class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span>{{ t('dealer_sales.order.over_limit_waits', { short: money(order.credit_short_minor, order.currency) }) }}<template v-if="!can.approve"> {{ t('dealer_sales.order.waiting') }}</template></span>
                </p>
                <p v-else-if="order.credit_result === 'warn' && order.credit_short_minor" class="mb-3 rounded-md bg-warn-soft px-3 py-2 text-[13px]">{{ t('dealer_sales.order.over_limit_warned', { short: money(order.credit_short_minor, order.currency) }) }}</p>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-3">
                    <div><dt class="text-muted">{{ t('dealer_sales.fields.dealer') }}</dt><dd>
                        <RouterLink :to="{ name: 'dealer-sales-dealer', params: { id: order.dealer_id } }" class="text-brand hover:underline">{{ order.dealer_name ?? '—' }}</RouterLink>
                        <span v-if="order.dealer_number" class="ms-1 font-mono text-[12px] text-muted" dir="ltr">{{ order.dealer_number }}</span></dd></div>
                    <div><dt class="text-muted">{{ t('dealer_sales.fields.warehouse') }}</dt><dd>{{ order.warehouse_name ?? '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('dealer_sales.fields.order_on') }}</dt><dd>{{ formatDate(order.order_on) }}</dd></div>
                    <div v-if="order.created_by"><dt class="text-muted">{{ t('dealer_sales.fields.created_by') }}</dt><dd>{{ order.created_by }}</dd></div>
                    <div v-if="order.submitted_by"><dt class="text-muted">{{ t('dealer_sales.fields.submitted_by') }}</dt><dd>{{ order.submitted_by }} · {{ formatDate(order.submitted_at) }}</dd></div>
                    <div v-if="order.approved_by"><dt class="text-muted">{{ t('dealer_sales.fields.approved_by') }}</dt><dd>{{ order.approved_by }} · {{ formatDate(order.approved_at) }}</dd></div>
                    <div v-if="order.note" class="sm:col-span-3"><dt class="text-muted">{{ t('dealer_sales.fields.note') }}</dt><dd class="whitespace-pre-line">{{ order.note }}</dd></div>
                </dl>

                <div v-if="credit" class="mt-4 rounded-md border border-line p-3 text-[13px]" :class="credit.result === 'block' ? 'bg-bad-soft' : credit.result === 'warn' ? 'bg-warn-soft' : ''">
                    <p class="mb-1 flex items-center gap-2 font-medium"><ShieldCheck class="size-4" aria-hidden="true" />{{ t(credit.result === 'block' ? `dealer_sales.order.credit_block_${credit.because}` : `dealer_sales.order.credit_${credit.result}`, { short: money(credit.short_minor, credit.currency), reason: credit.hold_reason ?? '—' }) }}</p>
                    <p class="text-muted">{{ t('dealer_sales.order.credit_line', { limit: money(credit.limit_minor, credit.currency), owed: money(credit.owed_minor, credit.currency), left: money(credit.available_minor, credit.currency) }) }}</p>
                </div>

                <div v-if="steps.length" class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4 print:hidden">
                    <AppButton v-for="name in steps" :key="name" :variant="STEP_VARIANTS[name]" :icon="STEP_ICONS[name]" :loading="busy === name" :disabled="name === 'submit' && credit?.result === 'block'" @click="step(name)">{{ t(`dealer_sales.order_steps.${name}`) }}</AppButton>
                </div>
            </section>

            <section class="card mb-5">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.order.items') }}</h2>
                <p v-if="!order.lines.length" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.order.no_lines') }}</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-[13.5px]">
                        <thead class="bg-surface-2 text-[12.5px] text-muted">
                            <tr>
                                <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('dealer_sales.fields.item') }}</th>
                                <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.quantity') }}</th>
                                <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.net_price') }}</th>
                                <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.amount') }}</th>
                                <th v-if="delivered" scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.delivered') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="line in order.lines" :key="line.id">
                                <td class="px-4 py-2"><span class="block font-medium">{{ line.item_name }}
                                    <AppBadge v-if="line.is_free" tone="ok" class="ms-1">{{ t('dealer_sales.order.free') }}</AppBadge></span><span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.sku }}</span>
                                    <span v-if="line.scheme_discount_minor > 0" class="block text-[12px] text-ok">{{ t('dealer_sales.order.scheme_off', { amount: money(line.scheme_discount_minor, order.currency) }) }}</span></td>
                                <td class="px-4 py-2 text-end tabular-nums">{{ qty(line.quantity_milli) }}</td>
                                <td class="px-4 py-2 text-end tabular-nums">{{ money(line.unit_price_minor, order.currency) }}
                                    <span v-if="line.list_price_minor !== null && line.list_price_minor !== line.unit_price_minor" class="block text-[12px] text-muted line-through">{{ money(line.list_price_minor, order.currency) }}</span></td>
                                <td class="px-4 py-2 text-end font-medium tabular-nums">{{ money(line.amount_minor, order.currency) }}</td>
                                <td v-if="delivered" class="px-4 py-2 text-end tabular-nums">{{ qty(line.delivered_milli) }}
                                    <span v-if="line.remaining_milli > 0" class="block text-[12px] text-muted">{{ t('dealer_sales.order.owed', { qty: qty(line.remaining_milli) }) }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- DL-4b: trade schemes the order was given; staff also see budget notes and schemes not reached. -->
            <section v-if="order.schemes?.applied?.length || order.schemes?.skipped?.length" class="card mb-5">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.order.schemes') }}</h2>
                <ul class="divide-y divide-line text-[13.5px]">
                    <li v-for="row in order.schemes.applied" :key="row.scheme_id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-2.5">
                        <span class="flex-1">{{ row.name }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></span>
                        <AppBadge v-if="row.over_budget" tone="warn" dot>{{ t('dealer_sales.order.over_budget') }}</AppBadge>
                        <span class="font-medium tabular-nums">{{ money(row.cost_minor, order.currency) }}</span>
                    </li>
                    <li v-for="row in order.schemes.skipped" :key="`skip-${row.scheme_id}`" class="flex flex-wrap items-center gap-x-3 px-5 py-2.5 text-muted">
                        <span class="flex-1">{{ row.name }} <span class="font-mono text-[12px]" dir="ltr">{{ row.number }}</span></span>
                        <span class="text-[12.5px]">{{ t(row.reason === 'combo_incomplete' ? 'dealer_sales.order.scheme_combo' : row.reason === 'below_slab' ? 'dealer_sales.order.scheme_below' : 'dealer_sales.order.scheme_skipped') }}</span>
                    </li>
                </ul>
            </section>

            <section v-if="order.deliveries.length" class="card mb-5">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.order.deliveries') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="delivery in order.deliveries" :key="delivery.id" class="px-5 py-3 text-[13.5px]">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span class="min-w-0 flex-1"><span class="font-mono font-medium" dir="ltr">{{ delivery.number }}</span> · {{ formatDate(delivery.delivered_on) }}<template v-if="delivery.delivered_by"> · {{ delivery.delivered_by }}</template></span>
                            <span class="font-medium tabular-nums">{{ money(delivery.value_minor, delivery.currency) }}</span>
                            <AppBadge v-if="delivery.invoice" :tone="delivery.invoice.status === 'draft' ? 'warn' : 'ok'">{{ t(delivery.invoice.status === 'draft' ? 'dealer_sales.order.invoice_draft' : 'dealer_sales.order.invoice_posted', { number: delivery.invoice.number ?? '' }) }}</AppBadge>
                            <AppButton v-if="can.return" size="sm" variant="secondary" :icon="PackageX" @click="returning = delivery.id">{{ t('dealer_sales.return.open') }}</AppButton>
                        </div>
                        <p class="mt-1 text-[12.5px] text-muted">{{ delivery.lines.map((line) => `${line.item_name} × ${qty(line.quantity_milli)}`).join(' · ') }}</p>
                        <p v-if="delivery.note" class="mt-1 text-[12.5px] text-muted">{{ delivery.note }}</p>
                    </li>
                </ul>
            </section>

            <section v-if="order.returns.length" class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.order.returns') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="row in order.returns" :key="row.id">
                        <RouterLink :to="{ name: 'dealer-sales-returns', query: { open: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-[13.5px] hover:bg-surface-2">
                            <span class="min-w-0 flex-1"><span class="font-mono font-medium" dir="ltr">{{ row.number }}</span> · {{ t(`dealer_sales.return_kinds.${row.kind}`) }} · {{ row.reason }}</span>
                            <span class="font-medium tabular-nums">{{ money(row.value_minor, row.currency) }}</span>
                            <AppBadge :tone="returnTone(row.status)" dot>{{ t(`dealer_sales.return_status.${row.status}`) }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>

        <OrderDialog :open="editing" :api="ds" :order="order" @close="editing = false" @saved="saved" />
        <DeliverDialog :open="delivering" :api="ds" :order="order" :allow-partial="lookups.data.value?.data?.allow_partial_delivery ?? false" @close="delivering = false" @saved="saved" />
        <ReturnDialog :open="!!returning" :api="ds" :delivery-id="returning" @close="returning = null" @saved="returned" />
    </PageFrame>
</template>
