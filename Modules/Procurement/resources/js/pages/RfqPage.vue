<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Award, Ban, BadgeCheck, Plus, Scale, Star } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, DateInput, MoneyInput, PageFrame, confirmAction, localToday, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatMoney } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import { day, formatQuantity, statusTone } from '../lib';

/**
 * One request for quotation: its lines, each supplier's quote, and the
 * comparison (per line the lowest price is marked with a star and in bold,
 * never by colour alone; approved suppliers carry a tick). A buyer adds or
 * replaces a supplier's quote and awards one: a draft purchase order at its
 * prices for the warehouse chosen.
 */
const procurement = procurementApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const record = useResource(() => procurement.get('rfqs', route.params.id));
const rfq = computed(() => record.data.value?.data ?? null);
const comparison = useResource(() => procurement.compare(route.params.id));
const grid = computed(() => comparison.data.value?.data ?? { lines: [], quotes: [], lowest_quote_id: null });
const lookups = useResource(() => procurement.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
const money = (amount) => (amount === undefined || amount === null ? '—' : formatMoney({ amount, currency: look.value?.currency }));
const reload = () => {
    record.reload();
    comparison.reload();
};

// A supplier's quote: a price for every line.
const quoting = ref(false);
const quote = reactive({ party_id: '', reference: '', valid_until: '', lead_days: '', prices: {} });
const quoteErrors = ref({});
const busy = ref(null);
function startQuote(existing = null) {
    quoteErrors.value = {};
    Object.assign(quote, { party_id: existing?.party_id ?? '', reference: existing?.reference ?? '', valid_until: existing?.valid_until ?? '', lead_days: existing?.lead_days ?? '', prices: {} });
    for (const line of grid.value.lines) quote.prices[line.id] = existing ? (line.prices[existing.id] ?? null) : null;
    quoting.value = true;
}
async function saveQuote() {
    const missing = Object.entries(quote.prices).filter(([, value]) => value === null).map(([id]) => id);
    if (!quote.party_id || missing.length) {
        quoteErrors.value = { ...(quote.party_id ? {} : { party_id: [t('procurement.rfq.errors.supplier')] }), ...Object.fromEntries(missing.map((id) => [`prices.${id}`, [t('procurement.rfq.errors.price')]])) };
        return;
    }
    busy.value = 'quote';
    try {
        await procurement.saveQuote(rfq.value.id, {
            base_version: rfq.value.version, party_id: quote.party_id, reference: quote.reference.trim() || null, valid_until: quote.valid_until || null,
            lead_days: String(quote.lead_days).trim() === '' ? null : Number(quote.lead_days), prices: quote.prices,
        });
        toast.success(t('procurement.rfq.quote_saved'));
        quoting.value = false;
        reload();
    } catch (error) {
        quoteErrors.value = error.errors ?? {};
        if (error.code === 'version_conflict') reload();
        if (!Object.keys(quoteErrors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// Award: the chosen quote becomes a draft purchase order.
const awarding = ref(false);
const award = reactive({ quote_id: '', warehouse_id: '', order_date: localToday(), expected_date: '' });
function startAward(quoteId) {
    Object.assign(award, { quote_id: quoteId, warehouse_id: award.warehouse_id || (look.value?.warehouses?.[0]?.id ?? ''), order_date: localToday(), expected_date: '' });
    awarding.value = true;
}
async function saveAward() {
    if (!award.warehouse_id) return;
    busy.value = 'award';
    try {
        const { data } = await procurement.step('rfqs', rfq.value.id, 'award', {
            base_version: rfq.value.version, quote_id: award.quote_id, warehouse_id: award.warehouse_id, order_date: award.order_date, expected_date: award.expected_date || null,
        });
        toast.success(t('procurement.rfq.awarded'));
        router.push({ name: 'procurement-order', params: { id: data.order_id } });
    } catch (error) {
        if (error.code === 'version_conflict') reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

async function cancel() {
    const confirmed = await confirmAction({ title: t('procurement.rfq.confirm_cancel_title'), message: t('procurement.rfq.confirm_cancel_text'), confirmLabel: t('procurement.steps.cancel'), danger: true });
    if (!confirmed) return;
    try {
        await procurement.step('rfqs', rfq.value.id, 'cancel', { base_version: rfq.value.version });
        toast.success(t('procurement.rfq.cancelled'));
        reload();
    } catch (error) {
        toast.error(error.message);
    }
}
const quoteName = (id) => grid.value.quotes.find((row) => row.id === id)?.supplier ?? '';
</script>

<template>
    <PageFrame guide="procurement.guide.rfq" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }" :title="`${t('procurement.rfq.title')} ${rfq?.number ?? ''}`" :description="t('procurement.rfq.text')" :resource="record" :skeleton-rows="6" width="full"
               :not-found="{ icon: Scale, title: t('procurement.rfq.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'procurement-rfqs' }" :icon="ArrowLeft" class="mb-3">{{ t('procurement.rfqs.title') }}</AppButton>
        </template>
        <template v-if="rfq" #eyebrow>
            <span class="mb-2 flex"><AppBadge :tone="statusTone(rfq.status)" dot>{{ t(`procurement.status.${rfq.status}`) }}</AppBadge></span>
        </template>
        <template v-if="rfq" #actions>
            <div class="flex flex-wrap gap-2">
                <AppButton v-if="rfq.can.quote" variant="primary" :icon="Plus" @click="startQuote()">{{ t('procurement.rfq.add_quote') }}</AppButton>
                <AppButton v-if="rfq.can.cancel" variant="ghost" :icon="Ban" @click="cancel">{{ t('procurement.steps.cancel') }}</AppButton>
            </div>
        </template>

        <template v-if="rfq">
            <section class="card mb-5 grid grid-cols-2 gap-4 p-5 sm:grid-cols-4">
                <div><p class="text-[12.5px] text-muted">{{ t('procurement.fields.due_date') }}</p><p class="text-[14px] font-medium">{{ day(rfq.due_date) }}</p></div>
                <div class="col-span-2"><p class="text-[12.5px] text-muted">{{ t('procurement.fields.note') }}</p><p class="text-[14px]">{{ rfq.note ?? '—' }}</p></div>
                <div v-if="rfq.requisition_id"><p class="text-[12.5px] text-muted">{{ t('procurement.rfq.requisition') }}</p>
                    <RouterLink :to="{ name: 'procurement-requisition', params: { id: rfq.requisition_id } }" class="text-[14px] text-brand-text underline">{{ t('procurement.common.open') }}</RouterLink></div>
            </section>

            <!-- The comparison: lines down, suppliers across. -->
            <section class="card overflow-x-auto">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('procurement.rfq.compare') }}</h2>
                <p v-if="!grid.quotes.length" class="px-5 py-4 text-[13px] text-muted">{{ t('procurement.rfq.no_quotes') }}</p>
                <table v-else class="w-full min-w-[36rem] text-[13.5px]">
                    <thead>
                        <tr class="border-b border-line text-start text-[12px] text-muted">
                            <th class="px-5 py-2 text-start font-medium">{{ t('procurement.lines.item') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('procurement.lines.quantity') }}</th>
                            <th v-for="row in grid.quotes" :key="row.id" class="px-3 py-2 text-end font-medium">
                                <span class="inline-flex items-center gap-1">{{ row.supplier }}<BadgeCheck v-if="row.approved_supplier" class="size-4 text-ok" :aria-label="t('procurement.rfq.approved_supplier')" /></span>
                                <span class="block font-normal">{{ row.lead_days !== null ? t('procurement.rfq.lead', { days: row.lead_days }) : '' }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="line in grid.lines" :key="line.id">
                            <td class="px-5 py-2.5">{{ line.item ?? '—' }} <span class="font-mono text-[11.5px] text-muted" dir="ltr">{{ line.sku }}</span></td>
                            <td class="tabular px-3 py-2.5 text-end">{{ formatQuantity(line.quantity_milli) }}</td>
                            <td v-for="row in grid.quotes" :key="row.id" class="tabular px-3 py-2.5 text-end" :class="line.lowest_quote_id === row.id ? 'font-semibold text-ok' : ''">
                                <Star v-if="line.lowest_quote_id === row.id" class="me-1 inline size-3.5" :aria-label="t('procurement.rfq.lowest')" />{{ money(line.prices[row.id]) }}
                            </td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-line">
                            <td class="px-5 py-3 font-semibold" colspan="2">{{ t('procurement.fields.total') }}</td>
                            <td v-for="row in grid.quotes" :key="row.id" class="tabular px-3 py-3 text-end" :class="grid.lowest_quote_id === row.id ? 'font-semibold text-ok' : 'font-medium'">
                                <Star v-if="grid.lowest_quote_id === row.id" class="me-1 inline size-3.5" :aria-label="t('procurement.rfq.lowest')" />{{ money(row.total_minor) }}
                                <span v-if="row.chosen" class="block text-[12px] font-normal">{{ t('procurement.rfq.chosen') }}</span>
                                <span v-if="row.valid_until" class="block text-[11.5px] font-normal text-muted">{{ t('procurement.rfq.valid_until', { date: day(row.valid_until) }) }}</span>
                                <span v-if="rfq.can.award" class="mt-2 flex justify-end gap-1">
                                    <AppButton size="sm" variant="ghost" @click="startQuote(row)">{{ t('procurement.common.edit') }}</AppButton>
                                    <AppButton size="sm" variant="secondary" :icon="Award" @click="startAward(row.id)">{{ t('procurement.rfq.award') }}</AppButton>
                                </span>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </section>
        </template>

        <AppDialog :open="quoting" :title="t('procurement.rfq.quote_title')" :description="t('procurement.rfq.quote_text')" :icon="Plus" @close="quoting = false">
            <p v-if="look && !look.vendors.length" class="rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted">{{ t('procurement.common.no_vendors') }}</p>
            <form v-else id="procurement-quote" class="grid gap-4" novalidate @submit.prevent="saveQuote">
                <AppField v-slot="{ id }" :label="t('procurement.fields.supplier')" :error="quoteErrors.party_id?.[0]">
                    <select :id="id" v-model="quote.party_id" class="field-input">
                        <option value="" disabled>{{ t('procurement.common.choose_supplier') }}</option>
                        <option v-for="vendor in look?.vendors ?? []" :key="vendor.id" :value="vendor.id">{{ vendor.name }}</option>
                    </select>
                </AppField>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <AppField v-slot="{ id }" :label="t('procurement.rfq.reference')" optional><input :id="id" v-model="quote.reference" class="field-input" maxlength="80" /></AppField>
                    <AppField v-slot="{ id }" :label="t('procurement.rfq.valid')" optional><DateInput :id="id" v-model="quote.valid_until" /></AppField>
                    <AppField v-slot="{ id }" :label="t('procurement.rfq.lead_days')" :error="quoteErrors.lead_days?.[0]" optional><input :id="id" v-model="quote.lead_days" inputmode="numeric" class="field-input tabular" dir="ltr" /></AppField>
                </div>
                <div v-for="line in grid.lines" :key="line.id">
                    <AppField v-slot="{ id }" :label="`${line.item ?? '—'} · ${formatQuantity(line.quantity_milli)}`" :error="quoteErrors[`prices.${line.id}`]?.[0]">
                        <MoneyInput :id="id" v-model="quote.prices[line.id]" :currency="look?.currency" />
                    </AppField>
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="quoting = false">{{ t('procurement.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="procurement-quote" :loading="busy === 'quote'">{{ t('procurement.common.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="awarding" :title="t('procurement.rfq.award_title', { supplier: quoteName(award.quote_id) })" :description="t('procurement.rfq.award_text')" :icon="Award" @close="awarding = false">
            <form id="procurement-award" class="grid gap-4" novalidate @submit.prevent="saveAward">
                <AppField v-slot="{ id }" :label="t('procurement.fields.warehouse')">
                    <select :id="id" v-model="award.warehouse_id" class="field-input">
                        <option v-for="warehouse in look?.warehouses ?? []" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option>
                    </select>
                </AppField>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('procurement.fields.order_date')"><DateInput :id="id" v-model="award.order_date" /></AppField>
                    <AppField v-slot="{ id }" :label="t('procurement.fields.expected_date')" optional><DateInput :id="id" v-model="award.expected_date" /></AppField>
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="awarding = false">{{ t('procurement.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="procurement-award" :icon="Award" :loading="busy === 'award'" :disabled="!award.warehouse_id">{{ t('procurement.rfq.award') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
