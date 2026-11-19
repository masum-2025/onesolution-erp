<script setup>
import { computed, ref } from 'vue';
import { Archive, LayoutGrid, Pencil, Plus } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../../api';
import { useFactorySetup } from '../../setup';
import { bpToPercent, formatMilli, variantLabel } from '../../lib';
import MarkerDialog from './MarkerDialog.vue';

/**
 * The order's markers: code, material, length, efficiency (flagged below the
 * company's warning line), pieces per ply, whether a lay used it. Made and
 * changed in MarkerDialog; retired (after a confirmation) when no longer
 * wanted, kept for the lays already cut on it.
 */
const props = defineProps({
    order: { type: Object, required: true },
    style: { type: Object, required: true },
    resource: { type: Object, required: true }, // useResource of api.markers
    canCut: { type: Boolean, default: false },
});
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const materials = useResource(() => api.requirements(props.order.id));
const rows = computed(() => props.resource.data.value?.data ?? []);

const editing = ref(null);
const dialogOpen = ref(false);
const open = (marker = null) => {
    editing.value = marker;
    dialogOpen.value = true;
};
function saved() {
    dialogOpen.value = false;
    props.resource.reload();
}

const retiring = ref(null);
const busy = ref(false);
async function retire() {
    busy.value = true;
    try {
        await api.retireMarker(props.order.id, retiring.value.id, { base_version: retiring.value.version });
        toast.success(t('factory_erp.markers.retired', { code: retiring.value.code }));
        retiring.value = null;
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('factory_erp.conflict') : error.message);
    } finally {
        busy.value = false;
        props.resource.reload();
    }
}
</script>

<template>
    <section class="card">
        <header class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
            <div class="min-w-0 flex-1">
                <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.markers.title') }}</h2>
                <p class="text-[12.5px] text-muted">{{ t('factory_erp.markers.text') }}</p>
            </div>
            <AppButton v-if="canCut" size="sm" variant="primary" :icon="Plus" @click="open()">{{ t('factory_erp.markers.new') }}</AppButton>
        </header>
        <SkeletonRows v-if="resource.loading.value && !resource.data.value" :rows="2" />
        <ErrorState v-else-if="resource.error.value" compact :error="resource.error.value" @retry="resource.reload()" />
        <EmptyState v-else-if="!rows.length" compact :icon="LayoutGrid" :title="t('factory_erp.markers.empty_title')" :text="t('factory_erp.markers.empty_text')" />
        <ul v-else class="divide-y divide-line">
            <li v-for="marker in rows" :key="marker.id" class="flex flex-wrap items-center gap-3 px-5 py-3" :class="marker.status === 'retired' ? 'opacity-70' : ''">
                <span class="grid h-9 min-w-9 shrink-0 place-items-center rounded-xl bg-subtle px-2 text-[13px] font-bold text-fg" dir="ltr">{{ marker.code }}</span>
                <div class="min-w-0 flex-1">
                    <p class="text-[13.5px] font-medium text-fg">
                        {{ marker.item_id ? setup.itemName(marker.item_id) : t('factory_erp.markers.no_material') }}
                        · {{ t('factory_erp.markers.length_value', { length: formatMilli(marker.length_milli), unit: marker.item_id ? setup.unitCode(marker.item_id) : '' }) }}
                        <template v-if="marker.efficiency_bp"> · {{ t('factory_erp.markers.efficiency_value', { percent: bpToPercent(marker.efficiency_bp) }) }}</template>
                    </p>
                    <p class="text-[12px] text-muted">
                        {{ marker.ratios.map((row) => `${variantLabel(row.variant_key) || t('factory_erp.sheet.pieces')} × ${formatNumber(row.ratio)}`).join(' · ') }}
                        · {{ t('factory_erp.markers.per_ply', { pieces: formatNumber(marker.pieces_per_ply) }) }}
                        <template v-if="marker.note"> · {{ marker.note }}</template>
                    </p>
                </div>
                <AppBadge v-if="marker.low_efficiency" tone="warn">{{ t('factory_erp.markers.low') }}</AppBadge>
                <AppBadge v-if="marker.status === 'retired'" tone="neutral">{{ t('factory_erp.markers.retired_badge') }}</AppBadge>
                <AppBadge v-else-if="marker.used" tone="brand">{{ t('factory_erp.markers.used') }}</AppBadge>
                <template v-if="canCut && marker.status === 'active'">
                    <AppButton size="sm" variant="ghost" :icon="Pencil" @click="open(marker)">{{ t('factory_erp.markers.edit') }}</AppButton>
                    <AppButton size="sm" variant="ghost" :icon="Archive" @click="retiring = marker">{{ t('factory_erp.markers.retire') }}</AppButton>
                </template>
            </li>
        </ul>

        <MarkerDialog :open="dialogOpen" :order="order" :style="style" :marker="editing" :materials="materials.data.value?.data ?? []" @close="dialogOpen = false" @saved="saved" />
        <AppDialog :open="retiring !== null" tone="bad" confirm :icon="Archive" :title="t('factory_erp.markers.retire_title', { code: retiring?.code ?? '' })" :description="t('factory_erp.markers.retire_text')" @close="retiring = null">
            <template #footer>
                <AppButton variant="ghost" @click="retiring = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="busy" @click="retire">{{ t('factory_erp.markers.retire') }}</AppButton>
            </template>
        </AppDialog>
    </section>
</template>
