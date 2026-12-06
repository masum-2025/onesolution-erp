<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, FileText, Printer, Tags } from 'lucide-vue-next';
import { PageFrame, PaperFooter, PaperHead } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { paperUnit } from '@/lib/paper';
import { barcodeModules } from '@/lib/barcode';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { cubicMetres, kilograms, variantLabel } from '../lib';

/**
 * A packing list on paper (?view=list, the default): order, buyer, style,
 * box, every carton and the totals per variant; or its carton labels
 * (?view=labels): the shipping mark with carton X of N, what is in it,
 * weights, size and the carton's code as a Code 128 barcode drawn here,
 * so nothing leaves the browser. Label size by rule (one 100 × 150 mm per
 * page, or four on an A4 sheet).
 */
const route = useRoute();
const api = factoryApi(currentOrganization().id);
const view = useResource(() => api.packingList(route.params.id));
const list = computed(() => view.data.value?.data ?? null);
const labels = computed(() => route.query.view === 'labels');
const total = computed(() => list.value?.cartons_list.length ?? 0);
const lastNo = computed(() => list.value?.cartons_list.at(-1)?.carton_no ?? 0);
const cartons = computed(() => (list.value?.cartons_list ?? []).map((carton) => ({ ...carton, modules: labels.value ? barcodeModules(carton.code) : null })));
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
const lineText = (lines) => lines.map((line) => `${variantLabel(line.variant_key) || '—'} × ${formatNumber(line.pieces)}`).join(', ');
const size = computed(() => (list.value?.carton_type ? `${list.value.carton_type.length_mm}×${list.value.carton_type.width_mm}×${list.value.carton_type.height_mm} mm` : '—'));
const printPage = () => window.print();
</script>

<template>
    <PageFrame :title="labels ? t('factory_erp.packing.labels_title', { number: list?.number ?? '' }) : t('factory_erp.packing.print_title', { number: list?.number ?? '' })" :description="t('factory_erp.packing.print_text')" :resource="view" width="full" own-paper>
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'fac-packing-one', params: { id: route.params.id } }">{{ t('factory_erp.packing.back_to_list') }}</AppButton>
            <AppButton v-if="labels" variant="ghost" :icon="FileText" :to="{ name: 'fac-packing-print', params: { id: route.params.id } }">{{ t('factory_erp.packing.print') }}</AppButton>
            <AppButton v-else variant="ghost" :icon="Tags" :to="{ name: 'fac-packing-print', params: { id: route.params.id }, query: { view: 'labels' } }">{{ t('factory_erp.packing.labels') }}</AppButton>
            <AppButton variant="primary" :icon="Printer" :disabled="!total" @click="printPage">{{ t('factory_erp.packing.print_now') }}</AppButton>
        </template>

        <div v-if="list && labels" class="labels" :class="list.carton_label_size === 'label_100x150' ? 'labels-single' : 'labels-four'">
            <article v-for="carton in cartons" :key="carton.id" class="label" dir="ltr">
                <p class="label-head"><b>{{ list.buyer_name ?? '' }}</b><span>{{ list.order.po_number ? `PO ${list.order.po_number}` : list.order.number }}</span></p>
                <p class="label-style">{{ list.style ? `${list.style.code} · ${list.style.name}` : list.order.number }}</p>
                <p class="label-no">{{ t('factory_erp.packing.carton_of', { no: formatNumber(carton.carton_no), last: formatNumber(lastNo) }) }}</p>
                <p class="label-lines">{{ lineText(carton.lines) }}</p>
                <p class="label-meta">
                    <span>{{ t('factory_erp.packing.pcs', { pieces: formatNumber(carton.pieces) }) }}</span>
                    <span>{{ t('factory_erp.packing.nw_gw', { net: formatNumber(kilograms(carton.net_grams)), gross: formatNumber(kilograms(carton.gross_grams)) }) }}</span>
                    <span>{{ size }}</span>
                </p>
                <svg v-if="carton.modules" class="label-bars" :viewBox="`0 0 ${carton.modules.length + 20} 40`" preserveAspectRatio="none" role="img" :aria-label="carton.code">
                    <rect v-for="bar in bars(carton.modules)" :key="bar.x" :x="bar.x + 10" y="0" :width="bar.width" height="40" fill="#000" />
                </svg>
                <p class="label-code">{{ carton.code }}</p>
            </article>
        </div>

        <article v-else-if="list" class="paper">
            <header class="paper-head">
                <PaperHead class="mb-4" :name="currentOrganization().name" :unit="paperUnit()" />
                <h1>{{ t('factory_erp.packing.paper_title') }} {{ list.number }}</h1>
                <dl>
                    <div><dt>{{ t('factory_erp.packing.buyer') }}</dt><dd>{{ list.buyer_name ?? '—' }}</dd></div>
                    <div><dt>{{ t('factory_erp.packing.order') }}</dt><dd>{{ list.order.number }}</dd></div>
                    <div><dt>{{ t('factory_erp.packing.po') }}</dt><dd>{{ list.order.po_number ?? '—' }}</dd></div>
                    <div><dt>{{ t('factory_erp.packing.style') }}</dt><dd>{{ list.style ? `${list.style.code} · ${list.style.name}` : '—' }}</dd></div>
                    <div><dt>{{ t('factory_erp.packing.box') }}</dt><dd>{{ size }}</dd></div>
                    <div><dt>{{ t('factory_erp.packing.status') }}</dt><dd>{{ t(`factory_erp.packing.statuses.${list.status}`) }}</dd></div>
                </dl>
            </header>
            <table>
                <thead>
                    <tr>
                        <th>{{ t('factory_erp.packing.carton_no') }}</th>
                        <th>{{ t('factory_erp.packing.contents') }}</th>
                        <th class="num">{{ t('factory_erp.packing.pieces') }}</th>
                        <th class="num">{{ t('factory_erp.packing.net_kg') }}</th>
                        <th class="num">{{ t('factory_erp.packing.gross_kg') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="carton in cartons" :key="carton.id">
                        <td>{{ carton.carton_no }}</td>
                        <td>{{ lineText(carton.lines) }}</td>
                        <td class="num">{{ formatNumber(carton.pieces) }}</td>
                        <td class="num">{{ formatNumber(kilograms(carton.net_grams)) }}</td>
                        <td class="num">{{ formatNumber(kilograms(carton.gross_grams)) }}</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr>
                        <th>{{ t('factory_erp.packing.total') }}</th>
                        <th>{{ t('factory_erp.packing.cartons_count', { count: formatNumber(list.cartons) }) }}</th>
                        <th class="num">{{ formatNumber(list.pieces) }}</th>
                        <th class="num">{{ formatNumber(kilograms(list.net_grams)) }}</th>
                        <th class="num">{{ formatNumber(kilograms(list.gross_grams)) }}</th>
                    </tr>
                </tfoot>
            </table>
            <p class="paper-foot">
                <span v-for="row in list.totals" :key="row.variant_key"><b>{{ variantLabel(row.variant_key) || '—' }}</b> {{ formatNumber(row.pieces) }}</span>
                <span><b>{{ t('factory_erp.packing.cbm') }}</b> {{ formatNumber(cubicMetres(list.volume_cm3)) }}</span>
            </p>
            <PaperFooter />
        </article>
    </PageFrame>
</template>

<style scoped>
.paper {
    background: #fff;
    color: #000;
    padding: 10mm;
    font-size: 9.5pt;
}
.paper-head h1 {
    font-size: 14pt;
    font-weight: 700;
    margin-block-end: 3mm;
}
.paper-head dl {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 1.5mm 6mm;
    margin-block-end: 5mm;
}
.paper-head dt {
    color: #555;
    font-size: 8pt;
}
.paper table {
    inline-size: 100%;
    border-collapse: collapse;
}
.paper th,
.paper td {
    border: 1px solid #c9ced6;
    padding: 1mm 2mm;
    text-align: start;
}
.paper .num {
    text-align: end;
}
.paper-foot {
    display: flex;
    flex-wrap: wrap;
    gap: 2mm 6mm;
    margin-block-start: 4mm;
}
.labels {
    display: grid;
    gap: 4mm;
}
.labels-four {
    grid-template-columns: repeat(auto-fill, minmax(90mm, 1fr));
}
.labels-single {
    grid-template-columns: repeat(auto-fill, 100mm);
}
.label {
    background: #fff;
    color: #000;
    border: 1px dashed #c9ced6;
    border-radius: 2mm;
    padding: 3mm 4mm;
    block-size: 130mm;
    display: flex;
    flex-direction: column;
    gap: 1.5mm;
    overflow: hidden;
    font-size: 10pt;
}
.labels-four .label {
    block-size: 128mm;
}
.label-head,
.label-meta {
    display: flex;
    justify-content: space-between;
    gap: 2mm;
    flex-wrap: wrap;
}
.label-head {
    font-size: 12pt;
}
.label-no {
    font-size: 20pt;
    font-weight: 700;
}
.label-lines {
    font-size: 11pt;
    flex: 1;
    overflow: hidden;
}
.label-bars {
    inline-size: 100%;
    block-size: 18mm;
}
.label-code {
    text-align: center;
    font-family: ui-monospace, monospace;
    font-size: 9pt;
}
@media print {
    .labels {
        gap: 0;
    }
    .labels-four {
        grid-template-columns: repeat(2, 1fr);
    }
    .label {
        border: 0;
        border-radius: 0;
        break-inside: avoid;
    }
    .labels-single .label {
        inline-size: 100mm;
        block-size: 150mm;
        break-after: page;
    }
}
</style>
