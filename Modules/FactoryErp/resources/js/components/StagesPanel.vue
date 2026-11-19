<script setup>
import { computed, reactive, ref } from 'vue';
import { Ban, Layers, Plus, TriangleAlert } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { enqueueOffline, offline } from '@/lib/offline';
import { newOpId } from '@/lib/billing';
import { formatDateTime, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { piecesOf, variantLabel, variantOf } from '../lib';

/**
 * Where an order's pieces are along its style's stages: for each stage what
 * came in (good pieces of the stage before), what finished (good and
 * rejects) and what waits there (WIP), per variant too. Pieces through a
 * stage nothing else reports into (wash, print, assemble …) are written
 * here with factory_erp.produce (offline too); cutting, sewing and the
 * store keep their own screens. A wrong entry is voided with a reason.
 */
const props = defineProps({
    order: { type: Object, required: true },
    style: { type: Object, required: true },
});
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const view = useResource(() => api.orderStages(props.order.id));
const stages = computed(() => view.data.value?.data?.stages ?? []);
const variants = computed(() => view.data.value?.data?.variants ?? []);
const moves = computed(() => view.data.value?.data?.moves ?? []);
const lines = computed(() => view.data.value?.meta?.lines ?? []);
const canWrite = computed(() => setup.can('produce') && props.order.status === 'in_production');
const stageName = (id) => stages.value.find((stage) => stage.id === id)?.name ?? '—';
const label = (key) => variantLabel(key) || t('factory_erp.sheet.pieces');
const busiest = computed(() => Math.max(0, ...stages.value.map((stage) => stage.totals.wip)));

// Writing pieces through a stage.
const writing = ref(false);
const form = reactive({ stageId: '', lineId: '' });
const typed = ref({});
const errors = ref({});
const saving = ref(false);
const writable = computed(() => stages.value.filter((stage) => stage.takes_moves));
const picked = computed(() => stages.value.find((stage) => stage.id === form.stageId));
const left = (key) => {
    const cell = picked.value?.cells?.[key];
    return cell ? cell.in - cell.good - cell.rejects : 0;
};
const rows = computed(() => variants.value.filter((key) => left(key) > 0));
const value = (key, field) => typed.value[key]?.[field] ?? '';
function setValue(key, field, text) {
    typed.value = { ...typed.value, [key]: { ...(typed.value[key] ?? {}), [field]: text } };
}
const bad = (key) => ['good', 'rejects'].some((field) => value(key, field) !== '' && piecesOf(value(key, field)) === null);
const over = (key) => (piecesOf(value(key, 'good')) ?? 0) + (piecesOf(value(key, 'rejects')) ?? 0) > left(key);
const cells = computed(() => rows.value
    .map((key) => ({ key, good: piecesOf(value(key, 'good')) ?? 0, rejects: piecesOf(value(key, 'rejects')) ?? 0 }))
    .filter((row) => row.good + row.rejects > 0));
const ready = computed(() => form.stageId && cells.value.length > 0 && !rows.value.some((key) => bad(key) || over(key)));
function openForm(stageId = '') {
    form.stageId = stageId || writable.value.find((stage) => stage.totals.wip > 0)?.id || writable.value[0]?.id || '';
    form.lineId = '';
    typed.value = {};
    errors.value = {};
    writing.value = true;
}
async function save() {
    const body = {
        order_id: props.order.id, stage_id: form.stageId, ...(form.lineId ? { line_id: form.lineId } : {}),
        lines: cells.value.map((row) => ({ variant: variantOf(props.style.variant_values ?? [], row.key), good: row.good, rejects: row.rejects })),
    };
    saving.value = true;
    errors.value = {};
    try {
        if (globalThis.navigator?.onLine === false) {
            await keepOffline(body);
            return;
        }
        await api.createStageMove({ ...body, op_id: newOpId() });
        toast.success(t('factory_erp.stages.saved', { stage: picked.value?.name ?? '' }));
        writing.value = false;
        view.reload();
    } catch (error) {
        if (error.code === 'network') {
            await keepOffline(body);
            return;
        }
        errors.value = error.errors ?? {};
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
async function keepOffline(body) {
    if (!offline.enabled) {
        toast.error(t('factory_erp.output.offline_off'));
        return;
    }
    await enqueueOffline('factory_erp.stage_move', 'create', body);
    toast.success(t('factory_erp.output.kept_offline'));
    writing.value = false;
}

// Voiding a wrong entry.
const voiding = ref(null);
const reason = ref('');
async function voidMove() {
    saving.value = true;
    try {
        await api.voidStageMove(voiding.value.id, { base_version: voiding.value.version, reason: reason.value.trim() });
        toast.success(t('factory_erp.stages.voided'));
        voiding.value = null;
        view.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div>
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="4" />
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <section v-else-if="!stages.length" class="card">
            <EmptyState :icon="Layers" :title="t('factory_erp.stages.none_title')" :text="t('factory_erp.stages.none_text')" />
        </section>
        <template v-else>
            <section class="card p-4">
                <header class="mb-3 flex flex-wrap items-center gap-2">
                    <h2 class="min-w-0 flex-1 text-[14px] font-semibold text-fg">{{ t('factory_erp.stages.title') }}</h2>
                    <AppButton v-if="canWrite && writable.length" variant="primary" size="sm" :icon="Plus" @click="openForm()">{{ t('factory_erp.stages.record') }}</AppButton>
                </header>
                <ol class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
                    <li v-for="stage in stages" :key="stage.id" class="rounded-xl border p-3" :class="stage.totals.wip > 0 && stage.totals.wip === busiest ? 'border-warn bg-warn-soft' : 'border-line bg-subtle'">
                        <p class="truncate text-[12px] font-medium text-muted">{{ stage.name }}</p>
                        <p class="tabular text-[18px] font-bold text-fg" :aria-label="t('factory_erp.stages.wip_of', { stage: stage.name, n: stage.totals.wip })">{{ formatNumber(stage.totals.wip) }}</p>
                        <p class="tabular text-[11.5px] text-muted">{{ t('factory_erp.wip.done_of', { done: formatNumber(stage.totals.good), in: formatNumber(stage.totals.in) }) }}</p>
                        <p v-if="stage.totals.rejects" class="tabular text-[11.5px] text-bad">{{ t('factory_erp.stages.rejects_n', { n: formatNumber(stage.totals.rejects) }) }}</p>
                        <p v-if="!stage.takes_moves" class="mt-1 text-[11px] text-muted">{{ t(`factory_erp.stages.from.${stage.counts_as}`) }}</p>
                        <p v-if="stage.idle_bundles" class="mt-1 flex items-center gap-1 text-[11.5px] font-medium text-warn">
                            <TriangleAlert class="h-3.5 w-3.5" aria-hidden="true" />{{ t('factory_erp.wip.idle_n', { n: formatNumber(stage.idle_bundles) }) }}
                        </p>
                    </li>
                </ol>
            </section>

            <section v-if="variants.length > 1" class="card mt-4 overflow-x-auto">
                <table class="w-full min-w-[520px] text-[13px]">
                    <caption class="px-4 pt-3 text-start text-[13px] font-semibold text-fg">{{ t('factory_erp.stages.by_variant') }}</caption>
                    <thead>
                        <tr class="border-b border-line text-[12px] text-muted">
                            <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('factory_erp.bundles.cols.variant') }}</th>
                            <th v-for="stage in stages" :key="stage.id" scope="col" class="px-3 py-2 text-end font-medium">{{ stage.name }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="key in variants" :key="key">
                            <th scope="row" class="px-4 py-2 text-start font-medium">{{ label(key) }}</th>
                            <td v-for="stage in stages" :key="stage.id" class="tabular px-3 py-2 text-end">
                                <span :class="stage.cells[key]?.wip ? 'font-semibold text-fg' : 'text-muted'">{{ formatNumber(stage.cells[key]?.wip ?? 0) }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p class="px-4 pb-3 text-[11.5px] text-muted">{{ t('factory_erp.stages.wip_hint') }}</p>
            </section>

            <section class="card mt-4">
                <header class="border-b border-line px-5 py-3"><h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.stages.entries') }}</h2></header>
                <EmptyState v-if="!moves.length" compact :icon="Layers" :title="t('factory_erp.stages.no_entries')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="move in moves" :key="move.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-2.5 text-[13px]" :class="move.voided_at ? 'opacity-60' : ''">
                        <span class="font-medium">{{ stageName(move.stage_id) }}</span>
                        <span class="min-w-0 flex-1 truncate text-muted">{{ label(move.variant_key) }} · {{ formatDateTime(move.created_at) }}<span v-if="move.voided_at"> · {{ t('factory_erp.downtime.voided_because', { reason: move.void_reason }) }}</span></span>
                        <AppBadge v-if="move.skipped" tone="neutral">{{ t('factory_erp.stages.skipped') }}</AppBadge>
                        <span class="tabular font-semibold text-ok">{{ formatNumber(move.good) }}</span>
                        <span v-if="move.rejects" class="tabular text-bad">−{{ formatNumber(move.rejects) }}</span>
                        <AppButton v-if="canWrite && !move.voided_at" size="sm" variant="ghost" :icon="Ban" :aria-label="t('factory_erp.cutting.void')" @click="voiding = move; reason = ''" />
                    </li>
                </ul>
            </section>
        </template>

        <AppDialog :open="writing" :icon="Layers" :title="t('factory_erp.stages.record')" :description="t('factory_erp.stages.dialog_text')" size="lg" @close="writing = false">
            <div class="grid gap-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('factory_erp.stages.stage')" :error="errors.stage_id?.[0] ?? null">
                        <select :id="id" v-model="form.stageId" class="field-input" @change="typed = {}">
                            <option v-for="stage in writable" :key="stage.id" :value="stage.id">{{ stage.name }} ({{ t('factory_erp.stages.waiting_n', { n: formatNumber(stage.totals.wip) }) }})</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.stages.line')" :hint="t('factory_erp.stages.line_hint')">
                        <select :id="id" v-model="form.lineId" class="field-input">
                            <option value="">{{ t('factory_erp.stages.no_line') }}</option>
                            <option v-for="line in lines" :key="line.id" :value="line.id">{{ line.code }} · {{ line.name }}</option>
                        </select>
                    </AppField>
                </div>
                <p v-if="!rows.length" class="rounded-xl bg-subtle p-3 text-[13px] text-muted">{{ t('factory_erp.stages.nothing_waiting') }}</p>
                <table v-else class="w-full text-[13px]">
                    <thead>
                        <tr class="text-[12px] text-muted">
                            <th scope="col" class="py-1 text-start font-medium">{{ t('factory_erp.bundles.cols.variant') }}</th>
                            <th scope="col" class="py-1 text-end font-medium">{{ t('factory_erp.stages.waiting') }}</th>
                            <th scope="col" class="py-1 text-end font-medium">{{ t('factory_erp.stages.good') }}</th>
                            <th scope="col" class="py-1 text-end font-medium">{{ t('factory_erp.stages.rejects') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="key in rows" :key="key">
                            <th scope="row" class="py-1.5 text-start font-medium">{{ label(key) }}</th>
                            <td class="tabular py-1.5 text-end text-muted">{{ formatNumber(left(key)) }}</td>
                            <td class="py-1.5 ps-2"><input :value="value(key, 'good')" class="field-input tabular ms-auto w-24 text-end" :class="bad(key) || over(key) ? 'border-bad' : ''" inputmode="numeric" :aria-label="t('factory_erp.stages.good_of', { variant: label(key) })" @input="setValue(key, 'good', $event.target.value)" /></td>
                            <td class="py-1.5 ps-2"><input :value="value(key, 'rejects')" class="field-input tabular ms-auto w-20 text-end" :class="bad(key) || over(key) ? 'border-bad' : ''" inputmode="numeric" :aria-label="t('factory_erp.stages.rejects_of', { variant: label(key) })" @input="setValue(key, 'rejects', $event.target.value)" /></td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="rows.some(over)" class="text-[12.5px] text-bad" role="alert">{{ t('factory_erp.stages.too_many') }}</p>
            </div>
            <template #footer>
                <AppButton variant="ghost" @click="writing = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="saving" :disabled="!ready" @click="save">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="voiding !== null" tone="bad" confirm :icon="Ban" :title="t('factory_erp.stages.void_title')" :description="t('factory_erp.stages.void_text')" @close="voiding = null">
            <AppField v-slot="{ id }" :label="t('factory_erp.steps.reason')">
                <input :id="id" v-model="reason" class="field-input" maxlength="300" :placeholder="t('factory_erp.output.void_hint')" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="voiding = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="saving" :disabled="reason.trim().length < 3" @click="voidMove">{{ t('factory_erp.cutting.void') }}</AppButton>
            </template>
        </AppDialog>
    </div>
</template>
