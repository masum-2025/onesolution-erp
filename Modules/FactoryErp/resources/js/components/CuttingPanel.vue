<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Ban, Scissors } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { formatMilli, variantLabel, variantLayout } from '../lib';
import BundlesPanel from './cutting/BundlesPanel.vue';
import CuttingSummaryPanel from './cutting/CuttingSummaryPanel.vue';
import LayDialog from './cutting/LayDialog.vue';
import MarkersPanel from './cutting/MarkersPanel.vue';

/**
 * The cutting room of an order, in four views (kept in the address as
 * ?cut=): lays (cut against ordered for each variant, every lay numbered
 * within the order, a wrong lay voided with a reason), markers, bundles
 * (tickets, bundle again, cut again) and the cut and material summary.
 * A new lay comes from a marker or by pieces (LayDialog). The first lay
 * puts a confirmed order into production, so the page reloads the order.
 */
const props = defineProps({
    order: { type: Object, required: true },
    style: { type: Object, required: true },
});
const emit = defineEmits(['changed']);
const route = useRoute();
const router = useRouter();
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const lays = useResource(() => api.cuttings(props.order.id));
const markers = useResource(() => api.markers(props.order.id));
const activeMarkers = computed(() => (markers.data.value?.data ?? []).filter((marker) => marker.status === 'active'));
const markerCode = (id) => (markers.data.value?.data ?? []).find((marker) => marker.id === id)?.code ?? '';
// The unit of a marker's material ("" for a lay by pieces or a marker without one).
const markerUnit = (id) => {
    const itemId = (markers.data.value?.data ?? []).find((marker) => marker.id === id)?.item_id;
    return itemId ? setup.unitCode(itemId) : '';
};
const cut = computed(() => lays.data.value?.meta?.cut ?? {});
const ordered = computed(() => Object.fromEntries((props.order.lines ?? []).map((line) => [line.variant_key, line.quantity])));
const axes = computed(() => props.style.variant_values ?? []);
const layout = computed(() => variantLayout(axes.value));
const names = computed(() => setup.attributeNames(props.style.attribute_set_id));
const label = (key) => variantLabel(key) || t('factory_erp.sheet.pieces');
const running = computed(() => ['confirmed', 'in_production'].includes(props.order.status));
const canCut = computed(() => running.value && setup.can('produce'));
const totalCut = computed(() => Object.values(cut.value).reduce((sum, value) => sum + value, 0));
const totalOrdered = computed(() => Object.values(ordered.value).reduce((sum, value) => sum + value, 0));
const percent = computed(() => (totalOrdered.value ? Math.min(100, Math.round((totalCut.value * 100) / totalOrdered.value)) : 0));
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const cellTone = (key) => {
    const done = cut.value[key] ?? 0;
    if (done >= (ordered.value[key] ?? 0)) return 'text-ok font-semibold';
    return done > 0 ? 'text-fg' : 'text-muted';
};

const VIEWS = ['lays', 'markers', 'bundles', 'summary'];
const view = computed({
    get: () => (VIEWS.includes(route.query.cut) ? route.query.cut : 'lays'),
    set: (value) => router.replace({ query: { ...route.query, cut: value } }),
});

// A new lay.
const making = ref(false);
function laySaved() {
    making.value = false;
    lays.reload();
    markers.reload();
    emit('changed');
}

// Voiding a wrong lay.
const voiding = ref(null);
const reason = ref('');
const busy = ref(false);
async function voidLay() {
    busy.value = true;
    try {
        await api.voidCutting(props.order.id, voiding.value.id, { base_version: voiding.value.version, reason: reason.value.trim() });
        toast.success(t('factory_erp.cutting.voided', { lay: formatNumber(voiding.value.lay_number) }));
        voiding.value = null;
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('factory_erp.conflict') : error.message);
    } finally {
        busy.value = false;
        lays.reload();
        markers.reload();
    }
}
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-center gap-3">
            <AppSegmented v-model="view" size="sm" class="min-w-0 flex-1" :label="t('factory_erp.cutting.title')" :options="VIEWS.map((value) => ({ value, label: t(`factory_erp.cutting.views.${value}`) }))" />
            <AppButton v-if="canCut" size="sm" variant="primary" :icon="Scissors" @click="making = true">{{ t('factory_erp.cutting.new') }}</AppButton>
        </div>

        <template v-if="view === 'lays'">
            <section class="card">
                <header class="border-b border-line px-5 py-3">
                    <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.cutting.title') }}</h2>
                    <p class="text-[12.5px] text-muted">{{ t('factory_erp.cutting.text', { cut: formatNumber(totalCut), ordered: formatNumber(totalOrdered), percent: formatNumber(percent) }) }}</p>
                </header>
                <div class="px-5 pt-3">
                    <div class="h-2 w-full overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100" :aria-label="t('factory_erp.cutting.title')">
                        <div class="h-full rounded-full bg-brand transition-all" :style="{ inlineSize: `${percent}%` }" />
                    </div>
                </div>
                <p v-if="setup.can('produce') && order.status === 'draft'" class="px-5 pt-3 text-[12.5px] text-muted">{{ t('factory_erp.cutting.confirm_first') }}</p>
                <div class="overflow-x-auto p-3 sm:p-4">
                    <table class="w-full min-w-max text-[13px]">
                        <thead>
                            <tr class="text-[12px] text-muted">
                                <th scope="col" class="px-2 py-2 text-start font-medium">{{ axes.slice(1).map((axis) => names[axis.code] || axis.code).join(' / ') }}</th>
                                <th v-for="column in layout.columns" :key="column" scope="col" class="px-2 py-2 text-center font-semibold text-fg-2">{{ column || t('factory_erp.sheet.pieces') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="row in layout.rows" :key="row.id">
                                <th scope="row" class="whitespace-nowrap px-2 py-1.5 text-start font-medium text-fg">{{ row.label }}</th>
                                <td v-for="column in layout.columns" :key="column" class="tabular px-2 py-1.5 text-center">
                                    <template v-if="ordered[layout.key(column, row)] || cut[layout.key(column, row)]">
                                        <span :class="cellTone(layout.key(column, row))">{{ formatNumber(cut[layout.key(column, row)] ?? 0) }}</span>
                                        <span class="text-[11.5px] text-muted"> / {{ formatNumber(ordered[layout.key(column, row)] ?? 0) }}</span>
                                    </template>
                                    <span v-else class="text-muted">·</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="card">
                <header class="border-b border-line px-5 py-3">
                    <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.cutting.lays') }}</h2>
                </header>
                <SkeletonRows v-if="lays.loading.value && !lays.data.value" :rows="2" />
                <ErrorState v-else-if="lays.error.value" compact :error="lays.error.value" @retry="lays.reload()" />
                <EmptyState v-else-if="!(lays.data.value?.data ?? []).length" compact :icon="Scissors" :title="t('factory_erp.cutting.empty_title')" :text="t('factory_erp.cutting.empty_text')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="lay in lays.data.value.data" :key="lay.id" class="flex flex-wrap items-center gap-3 px-5 py-3" :class="lay.voided_at ? 'opacity-70' : ''">
                        <span class="tabular grid size-9 shrink-0 place-items-center rounded-xl bg-subtle text-[13px] font-bold text-fg">{{ formatNumber(lay.lay_number) }}</span>
                        <div class="min-w-0 flex-1">
                            <p class="text-[13.5px] font-medium text-fg" :class="lay.voided_at ? 'line-through' : ''">
                                {{ t('factory_erp.cutting.lay_pieces', { lay: formatNumber(lay.lay_number), pieces: formatNumber(lay.pieces) }) }}
                                <template v-if="lay.marker_id"> · {{ t('factory_erp.lay.on_marker', { code: markerCode(lay.marker_id), plies: formatNumber(lay.plies) }) }}</template>
                            </p>
                            <p class="text-[12px] text-muted">
                                {{ day(lay.cut_on) }} · {{ lay.lines.map((line) => `${label(line.variant_key)} ${formatNumber(line.quantity)}`).join(' · ') }}
                                <template v-if="lay.table_no"> · {{ t('factory_erp.lay.table_value', { table: lay.table_no }) }}</template>
                                <template v-if="lay.used_milli !== null && lay.used_milli !== undefined"> · {{ t('factory_erp.lay.used_value', { quantity: formatMilli(lay.used_milli), unit: markerUnit(lay.marker_id) }) }}</template>
                                <template v-if="!lay.voided_at && lay.bundles"> · {{ t('factory_erp.lay.bundles_value', { bundles: formatNumber(lay.bundles) }) }}</template>
                                <template v-if="lay.note"> · {{ lay.note }}</template>
                            </p>
                            <p v-if="lay.rolls?.length" class="text-[12px] text-muted">
                                {{ lay.rolls.map((roll) => [roll.roll_no, roll.shade, t('factory_erp.lay.roll_plies', { plies: formatNumber(roll.plies) })].filter(Boolean).join(' ')).join(' · ') }}
                            </p>
                            <p v-if="lay.voided_at" class="text-[12px] text-bad">{{ t('factory_erp.cutting.voided_because', { reason: lay.void_reason }) }}</p>
                        </div>
                        <AppBadge v-if="lay.voided_at" tone="bad">{{ t('factory_erp.cutting.void_badge') }}</AppBadge>
                        <AppButton v-else-if="canCut" size="sm" variant="ghost" :icon="Ban" @click="voiding = lay; reason = ''">{{ t('factory_erp.cutting.void') }}</AppButton>
                    </li>
                </ul>
            </section>
        </template>

        <MarkersPanel v-else-if="view === 'markers'" :order="order" :style="style" :resource="markers" :can-cut="canCut" />
        <BundlesPanel v-else-if="view === 'bundles'" :order="order" :lays="lays.data.value?.data ?? []" :can-cut="canCut" @changed="lays.reload()" />
        <CuttingSummaryPanel v-else :order="order" />

        <LayDialog :open="making" :order="order" :style="style" :markers="activeMarkers" :cut="cut" :ordered="ordered" @close="making = false" @saved="laySaved" />

        <AppDialog :open="voiding !== null" tone="bad" confirm :icon="Ban" :title="t('factory_erp.cutting.void_title', { lay: formatNumber(voiding?.lay_number ?? 0) })" :description="t('factory_erp.cutting.void_text')" @close="voiding = null">
            <AppField v-slot="{ id }" :label="t('factory_erp.steps.reason')">
                <input :id="id" v-model="reason" class="field-input" maxlength="300" :placeholder="t('factory_erp.cutting.void_hint')" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="voiding = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="busy" :disabled="reason.trim().length < 3" @click="voidLay">{{ t('factory_erp.cutting.void') }}</AppButton>
            </template>
        </AppDialog>
    </div>
</template>
