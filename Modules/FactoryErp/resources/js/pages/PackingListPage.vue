<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Ban, CheckCircle2, Layers, Pencil, Printer, RotateCcw, ScanLine, Tags } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { enqueueOffline, offline } from '@/lib/offline';
import { newOpId } from '@/lib/billing';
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

// Pack scan: a barcode reader types the carton's code and presses Enter. Without a network the scan is kept (Offline mode).
const canScan = computed(() => list.value?.status === 'confirmed' && list.value.can.pack);
const scanCode = ref('');
const scanPallet = ref('');
const lastScan = ref(null);
const scanInput = ref(null);
async function scan() {
    const code = scanCode.value.trim();
    if (!code) return;
    scanCode.value = '';
    try {
        const { data, meta } = await api.packingScan({ code, ...(scanPallet.value.trim() ? { pallet_no: scanPallet.value.trim() } : {}), op_id: newOpId() });
        lastScan.value = { ok: true, text: t(meta.already ? 'factory_erp.packing.scan_again' : 'factory_erp.packing.scan_ok', { no: formatNumber(data.carton_no), packed: formatNumber(meta.list.packed), cartons: formatNumber(meta.list.cartons) }) };
        view.reload();
    } catch (error) {
        if (error.code === 'network' && offline.enabled) {
            await enqueueOffline('factory_erp.carton_pack', 'create', { code, ...(scanPallet.value.trim() ? { pallet_no: scanPallet.value.trim() } : {}) });
            lastScan.value = { ok: true, text: t('factory_erp.packing.scan_kept', { code }) };
        } else {
            lastScan.value = { ok: false, text: error.message };
        }
    } finally {
        scanInput.value?.focus();
    }
}
const packedShare = computed(() => (list.value?.cartons ? Math.round((list.value.packed / list.value.cartons) * 100) : 0));

async function unpack(carton) {
    const yes = await confirmAction({ title: t('factory_erp.packing.unpack_title', { no: carton.carton_no }), message: t('factory_erp.packing.unpack_text'), confirmLabel: t('factory_erp.packing.unpack') });
    if (!yes) return;
    try {
        await api.unpackCarton(list.value.id, carton.id);
        view.reload();
    } catch (error) {
        toast.error(error.message);
    }
}

// Cartons from–to on a pallet (empty pallet: taken off).
const palleting = ref(false);
const pallet = reactive({ from_no: '', to_no: '', pallet_no: '' });
function openPallet() {
    const numbers = list.value.cartons_list.map((carton) => carton.carton_no);
    Object.assign(pallet, { from_no: String(numbers[0] ?? 1), to_no: String(numbers.at(-1) ?? 1), pallet_no: '' });
    palleting.value = true;
}
async function savePallet() {
    busy.value = true;
    try {
        const { meta } = await api.packingPallet(list.value.id, { from_no: Number.parseInt(pallet.from_no, 10), to_no: Number.parseInt(pallet.to_no, 10), pallet_no: pallet.pallet_no.trim() || null });
        toast.success(t('factory_erp.packing.pallet_saved', { count: formatNumber(meta.changed) }));
        palleting.value = false;
        view.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
const cartonTone = (status) => ({ planned: 'neutral', packed: 'brand', loaded: 'ok' }[status] ?? 'neutral');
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

            <section v-if="list.status !== 'draft'" class="card mt-4 grid gap-3 p-5">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="flex-1 text-[15px] font-semibold text-fg">{{ t('factory_erp.packing.packed_title') }}</h2>
                    <span class="text-[13px] text-muted">{{ t('factory_erp.packing.packed_count', { packed: formatNumber(list.packed), cartons: formatNumber(list.cartons) }) }}</span>
                    <span v-if="list.shipment_number" class="text-[13px] text-muted">{{ t('factory_erp.packing.on_shipment', { number: list.shipment_number }) }}</span>
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="packedShare" aria-valuemin="0" aria-valuemax="100">
                    <div class="h-full bg-brand" :style="{ inlineSize: `${packedShare}%` }" />
                </div>
                <form v-if="canScan" class="grid gap-3 sm:grid-cols-[1fr_10rem_auto] sm:items-end" @submit.prevent="scan">
                    <AppField v-slot="{ id }" :label="t('factory_erp.packing.scan_label')" :hint="t('factory_erp.packing.scan_hint')">
                        <input :id="id" ref="scanInput" v-model="scanCode" class="field-input font-mono" dir="ltr" autocomplete="off" autofocus maxlength="48" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.packing.pallet')">
                        <input :id="id" v-model="scanPallet" class="field-input" maxlength="20" />
                    </AppField>
                    <AppButton type="submit" variant="primary" :icon="ScanLine" :disabled="!scanCode.trim()">{{ t('factory_erp.packing.scan') }}</AppButton>
                </form>
                <p v-if="lastScan" class="text-[13px]" :class="lastScan.ok ? 'text-ok' : 'text-bad'" aria-live="polite">{{ lastScan.text }}</p>
            </section>

            <section class="card mt-4 overflow-x-auto">
                <div v-if="list.can.pack && ['draft', 'confirmed'].includes(list.status)" class="flex justify-end px-4 pt-3">
                    <AppButton size="sm" variant="ghost" :icon="Layers" @click="openPallet">{{ t('factory_erp.packing.set_pallet') }}</AppButton>
                </div>
                <table class="w-full text-[13px]">
                    <thead class="text-start text-muted">
                        <tr>
                            <th class="px-4 py-2 text-start">{{ t('factory_erp.packing.carton_no') }}</th>
                            <th class="px-4 py-2 text-start">{{ t('factory_erp.packing.contents') }}</th>
                            <th class="px-4 py-2 text-end">{{ t('factory_erp.packing.pieces') }}</th>
                            <th class="px-4 py-2 text-end">{{ t('factory_erp.packing.gross_kg') }}</th>
                            <th class="px-4 py-2 text-start">{{ t('factory_erp.packing.pallet') }}</th>
                            <th class="px-4 py-2 text-start">{{ t('factory_erp.packing.status') }}</th>
                            <th class="hidden px-4 py-2 text-start sm:table-cell">{{ t('factory_erp.packing.code') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="carton in list.cartons_list" :key="carton.id">
                            <td class="px-4 py-1.5 font-mono font-semibold" dir="ltr">{{ carton.carton_no }}</td>
                            <td class="px-4 py-1.5">{{ lineText(carton.lines) }}</td>
                            <td class="px-4 py-1.5 text-end">{{ formatNumber(carton.pieces) }}</td>
                            <td class="px-4 py-1.5 text-end">{{ formatNumber(kilograms(carton.gross_grams)) }}</td>
                            <td class="px-4 py-1.5">{{ carton.pallet_no ?? '—' }}</td>
                            <td class="px-4 py-1.5">
                                <span class="inline-flex items-center gap-1">
                                    <AppBadge :tone="cartonTone(carton.status)" dot>{{ t(`factory_erp.packing.carton_statuses.${carton.status}`) }}</AppBadge>
                                    <AppButton v-if="carton.status === 'packed' && canScan" size="sm" variant="ghost" :icon="RotateCcw" :aria-label="t('factory_erp.packing.unpack_title', { no: carton.carton_no })" @click="unpack(carton)" />
                                </span>
                            </td>
                            <td class="hidden px-4 py-1.5 font-mono text-[12px] text-muted sm:table-cell" dir="ltr">{{ carton.code }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>

        <AppDialog :open="palleting" :icon="Layers" :title="t('factory_erp.packing.set_pallet')" :description="t('factory_erp.packing.pallet_text')" @close="palleting = false">
            <form class="grid grid-cols-3 gap-3" @submit.prevent="savePallet">
                <AppField v-slot="{ id }" :label="t('factory_erp.packing.from_no')"><input :id="id" v-model="pallet.from_no" class="field-input" type="number" inputmode="numeric" min="1" /></AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.packing.to_no')"><input :id="id" v-model="pallet.to_no" class="field-input" type="number" inputmode="numeric" min="1" /></AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.packing.pallet')"><input :id="id" v-model="pallet.pallet_no" class="field-input" maxlength="20" /></AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="palleting = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" @click="savePallet">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>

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
