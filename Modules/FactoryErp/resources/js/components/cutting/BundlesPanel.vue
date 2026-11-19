<script setup>
import { computed, ref } from 'vue';
import { Layers, Printer, RefreshCw, RotateCcw } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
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
import { piecesOf, variantLabel } from '../../lib';
import RecutDialog from './RecutDialog.vue';

/**
 * The order's live bundles, lay by lay: number, code, variant, shade, plies,
 * pieces and pieces cut again. Per lay: print its tickets, or bundle it
 * again with another size (refused once a piece of it was cut again).
 * Per bundle: cut damaged pieces again.
 */
const props = defineProps({
    order: { type: Object, required: true },
    lays: { type: Array, default: () => [] }, // the order's lays (live and voided)
    canCut: { type: Boolean, default: false },
});
const emit = defineEmits(['changed']);
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const bundles = useResource(() => api.bundles(props.order.id));
const groups = computed(() => {
    const rows = bundles.data.value?.data ?? [];
    return props.lays.filter((lay) => !lay.voided_at).map((lay) => ({ lay, bundles: rows.filter((row) => row.cutting_id === lay.id) })).filter((group) => group.bundles.length);
});
const plies = (bundle) => (bundle.ply_from ? `${formatNumber(bundle.ply_from)}–${formatNumber(bundle.ply_to)}` : '');

const recutting = ref(null);
function recutSaved() {
    recutting.value = null;
    bundles.reload();
}

const rebundling = ref(null);
const size = ref('');
const busy = ref(false);
const sizeCount = computed(() => (size.value === '' ? null : piecesOf(size.value)));
async function rebundle() {
    busy.value = true;
    try {
        const made = await api.rebundle(props.order.id, rebundling.value.id, { base_version: rebundling.value.version, ...(sizeCount.value ? { bundle_size: sizeCount.value } : {}) });
        toast.success(t('factory_erp.bundles.remade', { lay: formatNumber(rebundling.value.lay_number), bundles: formatNumber(made.data.length) }));
        rebundling.value = null;
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('factory_erp.conflict') : error.message);
    } finally {
        busy.value = false;
        bundles.reload();
        emit('changed');
    }
}
</script>

<template>
    <section class="card">
        <header class="border-b border-line px-5 py-3">
            <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.bundles.title') }}</h2>
            <p class="text-[12.5px] text-muted">{{ t('factory_erp.bundles.text', { size: formatNumber(setup.rules.value.bundle_size ?? 0) }) }}</p>
        </header>
        <SkeletonRows v-if="bundles.loading.value && !bundles.data.value" :rows="3" />
        <ErrorState v-else-if="bundles.error.value" compact :error="bundles.error.value" @retry="bundles.reload()" />
        <EmptyState v-else-if="!groups.length" compact :icon="Layers" :title="t('factory_erp.bundles.empty_title')" :text="t('factory_erp.bundles.empty_text')" />
        <div v-else class="divide-y divide-line">
            <div v-for="group in groups" :key="group.lay.id" class="px-5 py-3">
                <div class="mb-2 flex flex-wrap items-center gap-2">
                    <p class="min-w-0 basis-full text-[13.5px] font-medium text-fg sm:flex-1 sm:basis-auto">
                        {{ t('factory_erp.bundles.lay', { lay: formatNumber(group.lay.lay_number), bundles: formatNumber(group.bundles.length), pieces: formatNumber(group.lay.pieces) }) }}
                    </p>
                    <AppButton size="sm" variant="ghost" :icon="Printer" :to="{ name: 'fac-bundle-tickets', params: { id: order.id }, query: { cutting: group.lay.id } }">{{ t('factory_erp.bundles.print') }}</AppButton>
                    <AppButton v-if="canCut" size="sm" variant="ghost" :icon="RefreshCw" @click="rebundling = group.lay; size = ''">{{ t('factory_erp.bundles.again') }}</AppButton>
                </div>
                <!-- Phone: one card per bundle (pieces and re-cut always in view). -->
                <ul class="divide-y divide-line sm:hidden">
                    <li v-for="bundle in group.bundles" :key="bundle.id" class="flex items-center gap-3 py-2">
                        <span class="tabular grid size-9 shrink-0 place-items-center rounded-xl bg-subtle text-[13px] font-bold">{{ formatNumber(bundle.number) }}</span>
                        <div class="min-w-0 flex-1">
                            <p class="text-[13.5px] font-medium text-fg">
                                {{ variantLabel(bundle.variant_key) || t('factory_erp.sheet.pieces') }} · {{ t('factory_erp.tickets_print.pieces', { pieces: formatNumber(bundle.quantity) }) }}
                                <AppBadge v-if="bundle.recut" tone="warn" class="ms-1">{{ t('factory_erp.bundles.recut', { pieces: formatNumber(bundle.recut) }) }}</AppBadge>
                            </p>
                            <p class="truncate text-[12px] text-muted">
                                <span class="font-mono" dir="ltr">{{ bundle.code }}</span>
                                <template v-if="bundle.shade"> · {{ t('factory_erp.tickets_print.shade', { shade: bundle.shade }) }}</template>
                                <template v-if="bundle.ply_from"> · {{ t('factory_erp.bundles.plies', { from: formatNumber(bundle.ply_from), to: formatNumber(bundle.ply_to) }) }}</template>
                            </p>
                        </div>
                        <AppButton v-if="canCut" size="sm" variant="ghost" :icon="RotateCcw" :aria-label="t('factory_erp.recut.title', { code: bundle.code })" @click="recutting = bundle" />
                    </li>
                </ul>
                <div class="hidden overflow-x-auto sm:block">
                    <table class="w-full min-w-max text-[13px]">
                        <thead>
                            <tr class="text-[12px] text-muted">
                                <th scope="col" class="px-2 py-1.5 text-start font-medium">{{ t('factory_erp.bundles.cols.number') }}</th>
                                <th scope="col" class="px-2 py-1.5 text-start font-medium">{{ t('factory_erp.bundles.cols.code') }}</th>
                                <th scope="col" class="px-2 py-1.5 text-start font-medium">{{ t('factory_erp.bundles.cols.variant') }}</th>
                                <th scope="col" class="px-2 py-1.5 text-start font-medium">{{ t('factory_erp.bundles.cols.shade') }}</th>
                                <th scope="col" class="px-2 py-1.5 text-start font-medium">{{ t('factory_erp.bundles.cols.plies') }}</th>
                                <th scope="col" class="px-2 py-1.5 text-end font-medium">{{ t('factory_erp.bundles.cols.pieces') }}</th>
                                <th scope="col" class="px-2 py-1.5 text-end font-medium"><span class="sr-only">{{ t('factory_erp.recut.save') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="bundle in group.bundles" :key="bundle.id">
                                <td class="tabular px-2 py-1.5 font-semibold">{{ formatNumber(bundle.number) }}</td>
                                <td class="px-2 py-1.5 font-mono text-[12px]" dir="ltr">{{ bundle.code }}</td>
                                <td class="px-2 py-1.5">{{ variantLabel(bundle.variant_key) || t('factory_erp.sheet.pieces') }}</td>
                                <td class="px-2 py-1.5">{{ bundle.shade || '—' }}</td>
                                <td class="tabular px-2 py-1.5 text-muted">{{ plies(bundle) || '—' }}</td>
                                <td class="tabular px-2 py-1.5 text-end">
                                    {{ formatNumber(bundle.quantity) }}
                                    <AppBadge v-if="bundle.recut" tone="warn" class="ms-1">{{ t('factory_erp.bundles.recut', { pieces: formatNumber(bundle.recut) }) }}</AppBadge>
                                </td>
                                <td class="px-2 py-1 text-end">
                                    <AppButton v-if="canCut" size="sm" variant="ghost" :icon="RotateCcw" :aria-label="t('factory_erp.recut.title', { code: bundle.code })" @click="recutting = bundle">{{ t('factory_erp.recut.short') }}</AppButton>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <RecutDialog :open="recutting !== null" :order-id="order.id" :bundle="recutting" @close="recutting = null" @saved="recutSaved" />
        <AppDialog :open="rebundling !== null" confirm :icon="RefreshCw" :title="t('factory_erp.bundles.again_title', { lay: formatNumber(rebundling?.lay_number ?? 0) })" :description="t('factory_erp.bundles.again_text')" @close="rebundling = null">
            <AppField v-slot="{ id }" :label="t('factory_erp.lay.bundle_size')" :hint="t('factory_erp.lay.bundle_size_hint', { size: formatNumber(setup.rules.value.bundle_size ?? 0) })" :error="size !== '' && !(sizeCount >= 1) ? t('factory_erp.lay.whole_number') : ''">
                <input :id="id" v-model="size" class="field-input tabular sm:w-40" inputmode="numeric" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="rebundling = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="size !== '' && !(sizeCount >= 1)" @click="rebundle">{{ t('factory_erp.bundles.again') }}</AppButton>
            </template>
        </AppDialog>
    </section>
</template>
