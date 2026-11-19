<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Printer, Tags } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { barcodeModules } from '@/lib/barcode';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { variantLabel } from '../lib';

/**
 * Bundle tickets to print: one lay's bundles (?cutting=) or all the order's
 * live ones, three across an A4 sheet. Each ticket: order, style, lay,
 * bundle number, variant, shade, plies, pieces and the bundle's code as a
 * Code 128 barcode drawn here as SVG, so nothing is sent anywhere to print.
 */
const route = useRoute();
const api = factoryApi(currentOrganization().id);
const cuttingId = computed(() => (typeof route.query.cutting === 'string' ? route.query.cutting : null));
const view = useResource(async () => {
    const [order, bundles, lays] = await Promise.all([
        api.order(route.params.id),
        api.bundles(route.params.id, cuttingId.value ? { cutting_id: cuttingId.value } : {}),
        api.cuttings(route.params.id),
    ]);
    return { data: { order: order.data, style: order.meta?.style ?? null, bundles: bundles.data, lays: lays.data } };
});
const order = computed(() => view.data.value?.data?.order ?? null);
const style = computed(() => view.data.value?.data?.style ?? null);
const layNumber = (id) => (view.data.value?.data?.lays ?? []).find((lay) => lay.id === id)?.lay_number ?? '';
const tickets = computed(() => (view.data.value?.data?.bundles ?? []).map((bundle) => ({ ...bundle, modules: barcodeModules(bundle.code) })));
// Bars of the SVG: each run of "1"s is one bar.
const bars = (modules) => {
    const out = [];
    for (let index = 0; index < modules.length; index++) {
        if (modules[index] !== '1') continue;
        let width = 1;
        while (modules[index + width] === '1') width++;
        out.push({ x: index, width });
        index += width - 1;
    }
    return out;
};
const printPage = () => window.print();
</script>

<template>
    <PageFrame :title="t('factory_erp.tickets_print.title', { number: order?.number ?? '' })" :description="t('factory_erp.tickets_print.text')" :resource="view" width="full" own-paper>
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'fac-order', params: { id: route.params.id }, query: { tab: 'cutting', cut: 'bundles' } }">{{ t('factory_erp.tickets_print.back') }}</AppButton>
            <AppButton variant="primary" :icon="Printer" :disabled="!tickets.length" @click="printPage">{{ t('factory_erp.tickets_print.print', { count: formatNumber(tickets.length) }) }}</AppButton>
        </template>
        <EmptyState v-if="!tickets.length" :icon="Tags" :title="t('factory_erp.bundles.empty_title')" :text="t('factory_erp.bundles.empty_text')" />
        <div v-else class="tickets">
            <article v-for="ticket in tickets" :key="ticket.id" class="ticket" dir="ltr">
                <p class="ticket-head"><b>{{ order.number }}</b><span>{{ style?.code }}</span></p>
                <p class="ticket-main">
                    <b class="ticket-no">#{{ ticket.number }}</b>
                    <span>{{ variantLabel(ticket.variant_key) || '—' }}</span>
                    <b>{{ t('factory_erp.tickets_print.pieces', { pieces: formatNumber(ticket.quantity) }) }}</b>
                </p>
                <p class="ticket-meta">
                    <span>{{ t('factory_erp.tickets_print.lay', { lay: formatNumber(layNumber(ticket.cutting_id)) }) }}</span>
                    <span v-if="ticket.shade">{{ t('factory_erp.tickets_print.shade', { shade: ticket.shade }) }}</span>
                    <span v-if="ticket.ply_from">{{ t('factory_erp.bundles.plies', { from: formatNumber(ticket.ply_from), to: formatNumber(ticket.ply_to) }) }}</span>
                </p>
                <svg v-if="ticket.modules" class="ticket-bars" :viewBox="`0 0 ${ticket.modules.length + 20} 40`" preserveAspectRatio="none" role="img" :aria-label="ticket.code">
                    <rect v-for="bar in bars(ticket.modules)" :key="bar.x" :x="bar.x + 10" y="0" :width="bar.width" height="40" fill="#000" />
                </svg>
                <p class="ticket-code">{{ ticket.code }}</p>
            </article>
        </div>
    </PageFrame>
</template>

<style scoped>
.tickets {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(62mm, 1fr));
    gap: 3mm;
}
.ticket {
    background: #fff;
    color: #000;
    border: 1px dashed #c9ced6;
    border-radius: 2mm;
    padding: 2mm 3mm;
    block-size: 40mm;
    display: flex;
    flex-direction: column;
    gap: 0.5mm;
    overflow: hidden;
    font-size: 8pt;
}
.ticket-head,
.ticket-main,
.ticket-meta {
    display: flex;
    justify-content: space-between;
    gap: 2mm;
    white-space: nowrap;
    overflow: hidden;
}
.ticket-main {
    font-size: 10pt;
    align-items: baseline;
}
.ticket-no {
    font-size: 12pt;
}
.ticket-bars {
    flex: 1;
    inline-size: 100%;
    min-block-size: 9mm;
}
.ticket-code {
    text-align: center;
    font-family: ui-monospace, monospace;
    font-size: 8pt;
}
@media print {
    .tickets {
        grid-template-columns: repeat(3, 1fr);
        gap: 0;
    }
    .ticket {
        border: 0;
        border-radius: 0;
        break-inside: avoid;
    }
}
</style>
