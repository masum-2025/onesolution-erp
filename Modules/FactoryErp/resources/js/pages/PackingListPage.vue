<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Ban, CheckCircle2, Pencil, Printer, Tags } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { cubicMetres, kilograms, packingTone, variantLabel } from '../lib';

/**
 * One packing list: its order, box and totals, pieces per variant, and
 * every carton (number, code, what is in it, weights). A draft can be
 * changed, confirmed (locked for shipping) or cancelled; a confirmed one
 * is cancelled only by a manager, with a reason. Print the list or the
 * carton labels.
 */
const api = factoryApi(currentOrganization().id);
const route = useRoute();
const view = useResource(() => api.packingList(route.params.id));
const list = computed(() => view.data.value?.data ?? null);
const busy = ref(false);

async function act(action, body = {}) {
    busy.value = true;
    try {
        await api.packingAction(list.value.id, action, { base_version: list.value.version, ...body });
        toast.success(t(`factory_erp.packing.done.${action}`, { number: list.value.number }));
        view.reload();
        return true;
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            view.reload();
            return false;
        }
        toast.error(error.message);
        return false;
    } finally {
        busy.value = false;
    }
}
async function confirmList() {
    const yes = await confirmAction({
        title: t('factory_erp.packing.confirm_title', { number: list.value.number }),
        message: t('factory_erp.packing.confirm_text', { cartons: formatNumber(list.value.cartons), pieces: formatNumber(list.value.pieces) }),
        confirmLabel: t('factory_erp.packing.confirm'),
    });
    if (yes) await act('confirm');
}
const cancelling = ref(false);
const reason = ref('');
async function cancelList() {
    if (await act('cancel', reason.value.trim() ? { reason: reason.value.trim() } : {})) cancelling.value = false;
}
const canCancel = computed(() => list.value && ((list.value.status === 'draft' && list.value.can.pack) || (list.value.status === 'confirmed' && !list.value.shipment_id && list.value.can.manage)));
const lineText = (lines) => lines.map((line) => `${variantLabel(line.variant_key) || '—'} × ${formatNumber(line.pieces)}`).join(', ');
</script>

<template>
    <PageFrame guide="factory_erp.guide.packing" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="list ? t('factory_erp.packing.one_title', { number: list.number }) : t('factory_erp.packing.title')" :description="list ? t('factory_erp.packing.one_text', { order: list.order.number }) : ''" :resource="view" width="lg">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'fac-packing' }">{{ t('factory_erp.packing.back') }}</AppButton>
            <template v-if="list">
                <AppButton variant="ghost" :icon="Printer" :to="{ name: 'fac-packing-print', params: { id: list.id } }">{{ t('factory_erp.packing.print') }}</AppButton>
                <AppButton variant="ghost" :icon="Tags" :to="{ name: 'fac-packing-print', params: { id: list.id }, query: { view: 'labels' } }">{{ t('factory_erp.packing.labels') }}</AppButton>
            </template>
        </template>
        <template v-if="list">
            <section class="card grid gap-3 p-5">
                <div class="flex flex-wrap items-center gap-3">
                    <AppBadge :tone="packingTone(list.status)" dot>{{ t(`factory_erp.packing.statuses.${list.status}`) }}</AppBadge>
                    <span class="text-[13px] text-muted">{{ t(`factory_erp.packing.methods.${list.method}`) }}</span>
                    <span class="flex-1" />
                    <AppButton v-if="list.status === 'draft' && list.can.pack" size="sm" variant="ghost" :icon="Pencil" :to="{ name: 'fac-packing-edit', params: { id: list.id } }">{{ t('factory_erp.packing.change') }}</AppButton>
                    <AppButton v-if="canCancel" size="sm" variant="danger-soft" :icon="Ban" @click="cancelling = true; reason = ''">{{ t('factory_erp.packing.cancel_list') }}</AppButton>
                    <AppButton v-if="list.status === 'draft' && list.can.pack" size="sm" variant="primary" :icon="CheckCircle2" :loading="busy" @click="confirmList">{{ t('factory_erp.packing.confirm') }}</AppButton>
                </div>
                <dl class="grid grid-cols-2 gap-3 text-[13px] sm:grid-cols-4">
                    <div><dt class="text-muted">{{ t('factory_erp.packing.order') }}</dt><dd class="font-medium text-fg">{{ list.order.number }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.packing.po') }}</dt><dd class="font-medium text-fg">{{ list.order.po_number ?? '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.packing.buyer') }}</dt><dd class="font-medium text-fg">{{ list.buyer_name ?? '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.packing.style') }}</dt><dd class="font-medium text-fg">{{ list.style ? `${list.style.code} · ${list.style.name}` : '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.packing.box') }}</dt><dd class="font-medium text-fg">{{ list.carton_type ? `${list.carton_type.code} (${list.carton_type.length_mm}×${list.carton_type.width_mm}×${list.carton_type.height_mm} mm)` : t('factory_erp.packing.no_box') }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.packing.cartons') }}</dt><dd class="font-medium text-fg">{{ formatNumber(list.cartons) }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.packing.pieces') }}</dt><dd class="font-medium text-fg">{{ formatNumber(list.pieces) }}</dd></div>
                    <div>
                        <dt class="text-muted">{{ t('factory_erp.packing.weights') }}</dt>
                        <dd class="font-medium text-fg">{{ t('factory_erp.packing.net_gross', { net: formatNumber(kilograms(list.net_grams)), gross: formatNumber(kilograms(list.gross_grams)) }) }}</dd>
                    </div>
                    <div><dt class="text-muted">{{ t('factory_erp.packing.cbm') }}</dt><dd class="font-medium text-fg">{{ formatNumber(cubicMetres(list.volume_cm3)) }}</dd></div>
                </dl>
                <p v-if="list.note" class="text-[13px] text-muted">{{ list.note }}</p>
                <p v-if="list.cancel_reason" class="text-[13px] text-bad">{{ t('factory_erp.packing.cancelled_why', { reason: list.cancel_reason }) }}</p>
            </section>

            <section class="card mt-4 p-5">
                <h2 class="text-[15px] font-semibold text-fg">{{ t('factory_erp.packing.per_variant') }}</h2>
                <ul class="mt-2 flex flex-wrap gap-2">
                    <li v-for="row in list.totals" :key="row.variant_key" class="rounded-lg bg-subtle px-3 py-1.5 text-[13px]">
                        <b>{{ variantLabel(row.variant_key) || '—' }}</b> · {{ formatNumber(row.pieces) }}
                    </li>
                </ul>
            </section>

            <section class="card mt-4 overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead class="text-start text-muted">
                        <tr>
                            <th class="px-4 py-2 text-start">{{ t('factory_erp.packing.carton_no') }}</th>
                            <th class="px-4 py-2 text-start">{{ t('factory_erp.packing.contents') }}</th>
                            <th class="px-4 py-2 text-end">{{ t('factory_erp.packing.pieces') }}</th>
                            <th class="px-4 py-2 text-end">{{ t('factory_erp.packing.gross_kg') }}</th>
                            <th class="hidden px-4 py-2 text-start sm:table-cell">{{ t('factory_erp.packing.code') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="carton in list.cartons_list" :key="carton.id">
                            <td class="px-4 py-1.5 font-mono font-semibold" dir="ltr">{{ carton.carton_no }}</td>
                            <td class="px-4 py-1.5">{{ lineText(carton.lines) }}</td>
                            <td class="px-4 py-1.5 text-end">{{ formatNumber(carton.pieces) }}</td>
                            <td class="px-4 py-1.5 text-end">{{ formatNumber(kilograms(carton.gross_grams)) }}</td>
                            <td class="hidden px-4 py-1.5 font-mono text-[12px] text-muted sm:table-cell" dir="ltr">{{ carton.code }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>

        <AppDialog :open="cancelling" :icon="Ban" :title="t('factory_erp.packing.cancel_title', { number: list?.number ?? '' })" :description="list?.status === 'confirmed' ? t('factory_erp.packing.cancel_confirmed_text') : t('factory_erp.packing.cancel_draft_text')" @close="cancelling = false">
            <AppField v-slot="{ id }" :label="t('factory_erp.packing.reason')">
                <input :id="id" v-model="reason" class="field-input" maxlength="300" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="cancelling = false">{{ t('factory_erp.packing.keep') }}</AppButton>
                <AppButton variant="danger" :loading="busy" :disabled="list?.status === 'confirmed' && !reason.trim()" @click="cancelList">{{ t('factory_erp.packing.cancel_list') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
