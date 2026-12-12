<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Ban, Check, FileText, Lock, PackageCheck, Send, ShoppingCart, Truck, X } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, DateInput, PageFrame, confirmAction, localToday, newOpId, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatMoney } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import LinesEditor from '../components/LinesEditor.vue';
import { day, decimalsOf, formatQuantity, milliToText, statusTone, toMilli, unitNameOf } from '../lib';

/**
 * One purchase order. A draft is a form: supplier, warehouse, dates, terms
 * and lines at a price. Once saved, the steps this reader may take show
 * (the server checks each again): submit, approve or send back (never the
 * buyer), send to the supplier, receive goods, cancel, close. Deliveries
 * list their goods receipt numbers; a buyer who also buys in Accounting
 * makes the supplier's draft bill from one. Print gives the order on paper
 * with the company's name.
 */
const procurement = procurementApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const isNew = computed(() => route.name === 'procurement-order-new');
const record = useResource(() => (isNew.value ? Promise.resolve({ data: null }) : procurement.get('orders', route.params.id)));
const order = computed(() => record.data.value?.data ?? null);
const editable = computed(() => isNew.value || order.value?.can?.edit);
const lookups = useResource(() => procurement.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
// PJ-7: the project an order is for (from Projects, when it is on).
const projectLabel = (project) => (project.code ? `${project.code} · ${project.name}` : project.name);
const currency = computed(() => order.value?.currency_code ?? look.value?.currency);
const money = (amount) => formatMoney({ amount, currency: currency.value });
const warehouseName = (id) => (look.value?.warehouses ?? []).find((row) => row.id === id)?.name ?? '—';

const form = reactive({ party_id: '', warehouse_id: '', order_date: localToday(), expected_date: '', terms: '', project_id: '', lines: [{ item_id: '', quantity: '', unit_price_minor: null, note: '' }] });
const errors = ref({});
const saving = ref(false);
const busy = ref(null);
const opId = newOpId();

watch([order, look], () => {
    if (order.value?.can?.edit) {
        Object.assign(form, {
            party_id: order.value.party_id, warehouse_id: order.value.warehouse_id, order_date: order.value.order_date, expected_date: order.value.expected_date ?? '', terms: order.value.terms ?? '', project_id: order.value.project_id ?? '',
            lines: order.value.lines.map((line) => ({ item_id: line.item_id, quantity: milliToText(line.quantity_milli), unit_price_minor: line.unit_price_minor, requisition_line_id: line.requisition_line_id, note: line.note ?? '' })),
        });
    } else if (isNew.value && !form.warehouse_id && look.value?.warehouses?.length) {
        form.warehouse_id = look.value.warehouses[0].id;
    }
}, { immediate: true });

const draftTotal = computed(() => form.lines.reduce((sum, line) => {
    const quantity = line.item_id ? toMilli(line.quantity, decimalsOf(look.value, line.item_id)) : null;
    return quantity === null || line.unit_price_minor === null ? sum : sum + Math.round((quantity * line.unit_price_minor) / 1000);
}, 0));

async function save() {
    const lines = [];
    const bad = {};
    form.lines.forEach((line, index) => {
        if (!line.item_id && !String(line.quantity).trim()) return;
        const decimals = decimalsOf(look.value, line.item_id);
        const quantity = line.item_id ? toMilli(line.quantity, decimals) : null;
        if (!line.item_id) bad[`lines.${index}`] = [t('procurement.lines.errors.item')];
        else if (quantity === null) bad[`lines.${index}`] = [t('procurement.lines.errors.quantity', { decimals })];
        else if (line.unit_price_minor === null) bad[`lines.${index}`] = [t('procurement.lines.errors.price')];
        else lines.push({ item_id: line.item_id, quantity_milli: quantity, unit_price_minor: line.unit_price_minor, requisition_line_id: line.requisition_line_id ?? null, note: line.note || null });
    });
    if (!lines.length) bad.lines = [t('procurement.lines.errors.none')];
    if (!form.party_id) bad.party_id = [t('procurement.rfq.errors.supplier')];
    if (Object.keys(bad).length) {
        errors.value = bad;
        return;
    }
    const body = { party_id: form.party_id, warehouse_id: form.warehouse_id, order_date: form.order_date, expected_date: form.expected_date || null, terms: form.terms.trim() || null, project_id: form.project_id || null, lines };
    saving.value = true;
    errors.value = {};
    try {
        if (isNew.value) {
            const { data } = await procurement.create('orders', { ...body, op_id: opId });
            toast.success(t('procurement.common.saved'));
            router.replace({ name: 'procurement-order', params: { id: data.id } });
        } else {
            await procurement.update('orders', order.value.id, { ...body, base_version: order.value.version });
            toast.success(t('procurement.common.saved'));
            record.reload();
        }
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

async function step(name) {
    const confirmed = await confirmAction({
        title: t(`procurement.order.confirm.${name}_title`),
        message: t(`procurement.order.confirm.${name}_text`),
        confirmLabel: t(`procurement.steps.${name}`),
        reason: name === 'reject' ? 'required' : 'none',
        danger: ['reject', 'cancel', 'close'].includes(name),
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        const { data } = await procurement.step('orders', order.value.id, name, { base_version: order.value.version, ...(name === 'reject' ? { reason: confirmed.reason } : {}) });
        toast.success(t(`procurement.order.done.${name === 'submit' && data.status === 'approved' ? 'submit_approved' : name}`));
        record.reload();
    } catch (error) {
        if (error.code === 'version_conflict') record.reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// The supplier's draft bill for a delivery.
const billing = ref(null);
const billDate = ref('');
function startBill(receipt) {
    billing.value = receipt;
    billDate.value = receipt.received_on;
}
async function makeBill() {
    busy.value = 'bill';
    try {
        await procurement.bill(billing.value.id, { base_version: billing.value.version, issue_date: billDate.value || null });
        toast.success(t('procurement.order.done.bill'));
        billing.value = null;
        record.reload();
    } catch (error) {
        if (error.code === 'version_conflict') record.reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// Print and export: the order's lines (PageFrame puts the company's name and the date on the paper).
const exported = computed(() => (order.value ? {
    module: 'procurement',
    page: 'procurement.order',
    subtitle: [order.value.supplier, day(order.value.order_date), warehouseName(order.value.warehouse_id)].filter(Boolean).join(' · '),
    columns: [
        { key: 'sku', label: t('procurement.lines.sku') },
        { key: 'item', label: t('procurement.lines.item') },
        { key: 'quantity', label: t('procurement.lines.quantity'), value: (line) => `${milliToText(line.quantity_milli)} ${unitNameOf(look.value, line.item_id)}`.trim() },
        { key: 'unit_price_minor', label: t('procurement.lines.unit_price'), type: 'money' },
        { key: 'value_minor', label: t('procurement.fields.total'), type: 'money' },
    ],
    rows: order.value.lines,
} : null));
</script>

<template>
    <PageFrame guide="procurement.guide.order" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }"
               :title="isNew ? t('procurement.orders.new') : `${t('procurement.order.title')} ${order?.number ?? ''}`" :description="isNew || editable ? t('procurement.order.text') : (order?.supplier ?? '')" :resource="record" :skeleton-rows="6" width="xl"
               :export="editable ? null : exported" :not-found="{ icon: ShoppingCart, title: t('procurement.order.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'procurement-orders' }" :icon="ArrowLeft" class="mb-3 print:hidden">{{ t('procurement.orders.title') }}</AppButton>
        </template>
        <template v-if="order" #eyebrow>
            <span class="mb-2 flex"><AppBadge :tone="statusTone(order.status)" dot>{{ t(`procurement.status.${order.status}`) }}</AppBadge></span>
        </template>
        <template v-if="order" #actions>
            <div class="flex flex-wrap gap-2 print:hidden">
                <AppButton v-if="order.can.receive" variant="primary" :icon="PackageCheck" :to="{ name: 'procurement-receive', params: { id: order.id } }">{{ t('procurement.steps.receive') }}</AppButton>
                <AppButton v-if="order.can.submit" variant="primary" :icon="Send" :loading="busy === 'submit'" @click="step('submit')">{{ t('procurement.steps.submit') }}</AppButton>
                <AppButton v-if="order.can.approve" variant="primary" :icon="Check" :loading="busy === 'approve'" @click="step('approve')">{{ t('procurement.steps.approve') }}</AppButton>
                <AppButton v-if="order.can.reject" variant="ghost" :icon="X" @click="step('reject')">{{ t('procurement.steps.reject') }}</AppButton>
                <AppButton v-if="order.can.send" variant="secondary" :icon="Truck" :loading="busy === 'send'" @click="step('send')">{{ t('procurement.steps.send') }}</AppButton>
                <AppButton v-if="order.can.close" variant="ghost" :icon="Lock" @click="step('close')">{{ t('procurement.steps.close') }}</AppButton>
                <AppButton v-if="order.can.cancel" variant="ghost" :icon="Ban" @click="step('cancel')">{{ t('procurement.steps.cancel') }}</AppButton>
            </div>
        </template>

        <p v-if="order?.reject_reason && order.status === 'draft'" class="mb-4 rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn print:hidden" role="status">{{ t('procurement.common.sent_back', { reason: order.reject_reason }) }}</p>
        <p v-if="order?.status === 'submitted'" class="mb-4 rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted print:hidden" role="status">{{ t('procurement.order.waiting') }}</p>

        <form v-if="editable" id="procurement-order" novalidate @submit.prevent="save">
            <section class="card mb-5 grid grid-cols-1 gap-4 p-5 sm:grid-cols-3">
                <AppField v-slot="{ id }" :label="t('procurement.fields.supplier')" :error="errors.party_id?.[0]">
                    <select :id="id" v-model="form.party_id" class="field-input">
                        <option value="" disabled>{{ t('procurement.common.choose_supplier') }}</option>
                        <option v-for="vendor in look?.vendors ?? []" :key="vendor.id" :value="vendor.id">{{ vendor.name }}</option>
                    </select>
                    <span v-if="look && !look.vendors.length" class="mt-1 block text-[12px] text-muted">{{ t('procurement.common.no_vendors') }}</span>
                </AppField>
                <AppField v-slot="{ id }" :label="t('procurement.fields.warehouse')" :error="errors.warehouse_id?.[0]">
                    <select :id="id" v-model="form.warehouse_id" class="field-input">
                        <option v-for="warehouse in look?.warehouses ?? []" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('procurement.fields.order_date')" :error="errors.order_date?.[0]"><DateInput :id="id" v-model="form.order_date" /></AppField>
                <AppField v-slot="{ id }" :label="t('procurement.fields.expected_date')" :error="errors.expected_date?.[0]" optional><DateInput :id="id" v-model="form.expected_date" /></AppField>
                <AppField v-slot="{ id }" :label="t('procurement.fields.terms')" :error="errors.terms?.[0]" optional class="sm:col-span-2">
                    <input :id="id" v-model="form.terms" class="field-input" maxlength="1000" :placeholder="t('procurement.order.terms_hint')" />
                </AppField>
                <AppField v-if="look?.projects?.length || form.project_id" v-slot="{ id }" :label="t('procurement.fields.project')" :hint="t('procurement.order.project_hint')" :error="errors.project_id?.[0]" optional class="sm:col-span-2">
                    <select :id="id" v-model="form.project_id" class="field-input">
                        <option value="">{{ t('procurement.order.no_project') }}</option>
                        <option v-if="order?.project && form.project_id && !look?.projects?.some((item) => item.id === form.project_id)" :value="form.project_id">{{ projectLabel(order.project) }}</option>
                        <option v-for="item in look?.projects ?? []" :key="item.id" :value="item.id">{{ projectLabel(item) }}</option>
                    </select>
                </AppField>
            </section>
            <LinesEditor :lines="form.lines" :lookups="look" price="required" :currency="currency" :errors="errors">
                <template #footer>
                    <span class="tabular text-[14px]">{{ t('procurement.fields.total') }}: <strong>{{ money(draftTotal) }}</strong></span>
                    <AppButton type="submit" form="procurement-order" variant="primary" :icon="Send" :loading="saving">{{ isNew ? t('procurement.common.save_draft') : t('procurement.common.save') }}</AppButton>
                </template>
            </LinesEditor>
        </form>

        <template v-else-if="order">
            <section class="card mb-5 grid grid-cols-2 gap-4 p-5 sm:grid-cols-4">
                <div><p class="text-[12.5px] text-muted">{{ t('procurement.fields.supplier') }}</p><p class="text-[14px] font-medium">{{ order.supplier ?? '—' }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('procurement.fields.warehouse') }}</p><p class="text-[14px] font-medium">{{ warehouseName(order.warehouse_id) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('procurement.fields.order_date') }}</p><p class="text-[14px] font-medium">{{ day(order.order_date) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('procurement.fields.expected_date') }}</p><p class="text-[14px] font-medium">{{ day(order.expected_date) }}</p></div>
                <div v-if="order.project" class="col-span-2 sm:col-span-3"><p class="text-[12.5px] text-muted">{{ t('procurement.fields.project') }}</p><p class="text-[14px]">{{ projectLabel(order.project) }}</p></div>
                <div class="col-span-2 sm:col-span-3"><p class="text-[12.5px] text-muted">{{ t('procurement.fields.terms') }}</p><p class="text-[14px]">{{ order.terms ?? '—' }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('procurement.fields.total') }}</p><p class="tabular text-[16px] font-semibold text-brand-text">{{ money(order.total_minor) }}</p></div>
            </section>
            <section class="card mb-5">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('procurement.lines.title') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="line in order.lines" :key="line.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-[13.5px]">
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ line.item ?? '—' }} <span class="font-mono text-[11.5px] text-muted" dir="ltr">{{ line.sku }}</span></span>
                            <span v-if="line.received_milli || line.rejected_milli" class="block text-[12px] text-muted">{{ t('procurement.order.received_line', { received: formatQuantity(line.received_milli), rejected: formatQuantity(line.rejected_milli) }) }}</span>
                        </span>
                        <span class="tabular">{{ formatQuantity(line.quantity_milli) }} {{ unitNameOf(look, line.item_id) }} × {{ money(line.unit_price_minor) }}</span>
                        <span class="tabular w-32 text-end font-semibold">{{ money(line.value_minor) }}</span>
                    </li>
                </ul>
            </section>
            <section v-if="order.receipts.length" class="card print:hidden">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('procurement.order.deliveries') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="receipt in order.receipts" :key="receipt.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3 text-[13.5px]">
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ day(receipt.received_on) }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ receipt.grn_number ?? t('procurement.order.all_rejected') }}</span></span>
                            <span v-if="receipt.delivery_note" class="block text-[12px] text-muted">{{ t('procurement.order.delivery_note', { note: receipt.delivery_note }) }}</span>
                        </span>
                        <span class="tabular font-semibold">{{ money(receipt.value_minor) }}</span>
                        <AppButton v-if="receipt.bill_id" size="sm" variant="ghost" :icon="FileText" :to="{ name: 'accounting-document', params: { id: receipt.bill_id } }">{{ t('procurement.order.open_bill') }}</AppButton>
                        <AppButton v-else-if="receipt.can.bill" size="sm" variant="secondary" :icon="FileText" @click="startBill(receipt)">{{ t('procurement.steps.bill') }}</AppButton>
                    </li>
                </ul>
            </section>
        </template>

        <AppDialog :open="!!billing" :title="t('procurement.order.bill_title')" :description="t('procurement.order.bill_text')" :icon="FileText" @close="billing = null">
            <form id="procurement-bill" class="grid gap-4" novalidate @submit.prevent="makeBill">
                <AppField v-slot="{ id }" :label="t('procurement.order.bill_date')"><DateInput :id="id" v-model="billDate" /></AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="billing = null">{{ t('procurement.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="procurement-bill" :icon="FileText" :loading="busy === 'bill'">{{ t('procurement.steps.bill') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
