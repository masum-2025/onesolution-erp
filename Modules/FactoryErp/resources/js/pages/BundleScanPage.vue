<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { ArrowRight, RotateCcw, ScanLine, Search } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { enqueueOffline, offline } from '@/lib/offline';
import { readPref, writePref } from '@/lib/storage';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { variantLabel } from '../lib';
import RecutDialog from '../components/cutting/RecutDialog.vue';

/**
 * Bundle scan, for a phone or a barcode scanner (it types the code and
 * presses Enter). "Find" shows the bundle's order, variant, shade, plies,
 * pieces, the stage it is at and where it went; damaged pieces are cut
 * again from here. "Move" sends each scanned bundle on to the stage picked
 * (and the line, at sewing), with the rejects typed for it: one scan per
 * bundle, the stage and line remembered on this phone. Without a network a
 * move is kept on the phone (Offline mode) and sent when it is back. The
 * last scans of this visit stay listed below (kept in the page only).
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const code = ref('');
const found = ref(null);
const position = ref(null);
const error = ref('');
const busy = ref(false);
const recent = ref([]);
const input = ref(null);
const canMove = computed(() => setup.can('produce'));

const mode = ref(readPref('factory.scan.mode', 'find') === 'move' ? 'move' : 'find');
const move = reactive({ stageCode: readPref('factory.scan.stage', ''), lineId: readPref('factory.scan.line', ''), rejects: '' });
watch(mode, (value) => writePref('factory.scan.mode', value));
watch(() => move.stageCode, (value) => writePref('factory.scan.stage', value));
watch(() => move.lineId, (value) => writePref('factory.scan.line', value));

// Stages of the active templates a bundle can be scanned at (by code: "wash" is the same step in every template).
const stageOptions = computed(() => {
    const seen = new Map();
    for (const template of setup.stageTemplates.value) {
        for (const stage of template.stages ?? []) {
            if (stage.counts_as !== 'cut' && !seen.has(stage.code)) seen.set(stage.code, { code: stage.code, name: stage.name, counts_as: stage.counts_as });
        }
    }
    return [...seen.values()];
});
const pickedStage = computed(() => stageOptions.value.find((stage) => stage.code === move.stageCode));
const lineList = useResource(() => api.lines({ active: 1 }));
const lines = computed(() => lineList.data.value?.data ?? []);
const needsLine = computed(() => pickedStage.value?.counts_as === 'sew');
const rejects = computed(() => (move.rejects === '' ? 0 : Number(move.rejects)));
const moveReady = computed(() => pickedStage.value && (!needsLine.value || move.lineId) && Number.isInteger(rejects.value) && rejects.value >= 0);

const stageName = (id) => position.value?.stages?.find((stage) => stage.id === id)?.name ?? '—';

async function look(text) {
    const [lookup, where] = await Promise.all([api.bundleByCode(text), api.bundlePosition(text)]);
    found.value = lookup.data;
    position.value = where.data;
    recent.value = [{ ...found.value, at: where.data.at?.name ?? null }, ...recent.value.filter((row) => row.id !== found.value.id)].slice(0, 10);
}

async function scan() {
    const text = code.value.trim();
    if (!text || busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        if (mode.value === 'move' && canMove.value) await moveTo(text, move.stageCode);
        else await look(text);
        code.value = '';
    } catch (failure) {
        if (failure.code === 'network' && mode.value === 'move') await keepOffline(text);
        else {
            error.value = failure.message;
            if (mode.value === 'find') found.value = null;
        }
    } finally {
        busy.value = false;
        input.value?.focus();
    }
}

// Sends a bundle on to the stage with that code (in its own order's stages).
async function moveTo(text, stageCode) {
    const where = (await api.bundlePosition(text)).data;
    const stage = where.stages.find((one) => one.code === stageCode);
    if (!stage) throw new Error(t('factory_erp.scan.stage_not_in_order', { stage: pickedStage.value?.name ?? stageCode }));
    const body = { code: text, stage_id: stage.id, rejects: rejects.value, ...(stage.counts_as === 'sew' ? { line_id: move.lineId } : {}) };
    const result = (await api.moveBundle({ ...body, op_id: newOpId() })).data;
    toast.success(t('factory_erp.scan.moved', { stage: stage.name, good: formatNumber(result.good), rejects: formatNumber(result.rejects) }));
    move.rejects = '';
    await look(text);
}

// Offline: the stage is known by its code only when every template has it as one stage.
async function keepOffline(text) {
    const ids = setup.stageTemplates.value.flatMap((template) => (template.stages ?? []).filter((stage) => stage.code === move.stageCode).map((stage) => stage.id));
    if (!offline.enabled || ids.length !== 1) {
        error.value = t(offline.enabled ? 'factory_erp.scan.offline_ambiguous' : 'factory_erp.output.offline_off');
        return;
    }
    await enqueueOffline('factory_erp.bundle_move', 'create', { code: text, stage_id: ids[0], rejects: rejects.value, ...(needsLine.value ? { line_id: move.lineId } : {}) });
    toast.success(t('factory_erp.output.kept_offline'));
    recent.value = [{ id: text, code: text, order_number: '—', variant_key: '', quantity: null, at: pickedStage.value?.name }, ...recent.value].slice(0, 10);
    code.value = '';
    move.rejects = '';
}

// From "Find": send the bundle on to one of the stages it may go to next.
async function sendNext(stage) {
    if (stage.counts_as === 'sew' && !move.lineId) {
        error.value = t('factory_erp.scan.pick_line');
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        const previous = move.stageCode;
        move.stageCode = stage.code;
        await moveTo(found.value.code, stage.code);
        move.stageCode = previous;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        busy.value = false;
    }
}

const recutting = ref(false);
async function recutSaved() {
    recutting.value = false;
    await look(found.value.code);
}
</script>

<template>
    <PageFrame guide="factory_erp.guide.bundles" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.scan.title')" :description="t('factory_erp.scan.text')" width="md">
        <section class="card p-5">
            <div v-if="canMove" class="mb-4 inline-flex rounded-xl bg-subtle p-1" role="radiogroup" :aria-label="t('factory_erp.scan.mode')">
                <button v-for="one in ['find', 'move']" :key="one" type="button" role="radio" :aria-checked="mode === one" class="rounded-lg px-4 py-1.5 text-[13px] font-medium" :class="mode === one ? 'bg-surface text-fg shadow-sm' : 'text-muted'" @click="mode = one">
                    {{ t(`factory_erp.scan.modes.${one}`) }}
                </button>
            </div>
            <div v-if="mode === 'move' && canMove" class="mb-4 grid gap-3 sm:grid-cols-3">
                <AppField v-slot="{ id }" :label="t('factory_erp.scan.to_stage')">
                    <select :id="id" v-model="move.stageCode" class="field-input">
                        <option value="" disabled>{{ t('factory_erp.scan.pick_stage') }}</option>
                        <option v-for="stage in stageOptions" :key="stage.code" :value="stage.code">{{ stage.name }}</option>
                    </select>
                </AppField>
                <AppField v-if="needsLine" v-slot="{ id }" :label="t('factory_erp.stages.line')">
                    <select :id="id" v-model="move.lineId" class="field-input">
                        <option value="" disabled>{{ t('factory_erp.scan.pick_line') }}</option>
                        <option v-for="line in lines" :key="line.id" :value="line.id">{{ line.code }} · {{ line.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.scan.rejects')" :hint="t('factory_erp.scan.rejects_hint')">
                    <input :id="id" v-model="move.rejects" class="field-input tabular" inputmode="numeric" maxlength="6" placeholder="0" />
                </AppField>
            </div>
            <form class="flex items-end gap-2" @submit.prevent="scan">
                <AppField v-slot="{ id }" class="flex-1" :label="t('factory_erp.scan.code')" :error="error">
                    <input :id="id" ref="input" v-model="code" class="field-input font-mono" dir="ltr" autocomplete="off" autofocus maxlength="60" :placeholder="t('factory_erp.scan.code_hint')" />
                </AppField>
                <AppButton v-if="mode === 'move' && canMove" type="submit" variant="primary" :icon="ArrowRight" :loading="busy" :disabled="!code.trim() || !moveReady">{{ t('factory_erp.scan.move') }}</AppButton>
                <AppButton v-else type="submit" variant="primary" :icon="Search" :loading="busy" :disabled="!code.trim()">{{ t('factory_erp.scan.find') }}</AppButton>
            </form>
        </section>

        <section v-if="found" class="card mt-5 p-5" aria-live="polite">
            <div class="flex flex-wrap items-center gap-2">
                <p class="min-w-0 flex-1 text-[16px] font-semibold text-fg">
                    {{ t('factory_erp.scan.bundle', { number: formatNumber(found.number) }) }}
                    <span class="ms-1 font-mono text-[12.5px] font-normal text-muted" dir="ltr">{{ found.code }}</span>
                </p>
                <AppBadge v-if="found.voided" tone="bad">{{ t('factory_erp.scan.voided') }}</AppBadge>
                <AppBadge v-if="found.recut" tone="warn">{{ t('factory_erp.bundles.recut', { pieces: formatNumber(found.recut) }) }}</AppBadge>
                <AppBadge v-if="position?.at" tone="brand">{{ t('factory_erp.scan.at', { stage: position.at.name }) }}</AppBadge>
            </div>
            <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-[13px] sm:grid-cols-3">
                <div><dt class="text-muted">{{ t('factory_erp.scan.order') }}</dt><dd><RouterLink class="font-medium text-brand hover:underline" :to="{ name: 'fac-order', params: { id: found.order_id }, query: { tab: 'stages' } }">{{ found.order_number }}</RouterLink></dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.bundles.cols.variant') }}</dt><dd class="font-medium">{{ variantLabel(found.variant_key) || t('factory_erp.sheet.pieces') }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.bundles.cols.pieces') }}</dt><dd class="tabular font-medium">{{ formatNumber(found.quantity) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.bundles.cols.shade') }}</dt><dd class="font-medium">{{ found.shade || '—' }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.bundles.cols.plies') }}</dt><dd class="tabular font-medium">{{ found.ply_from ? `${formatNumber(found.ply_from)}–${formatNumber(found.ply_to)}` : '—' }}</dd></div>
            </dl>
            <div v-if="position?.trail?.length" class="mt-4">
                <h3 class="text-[12.5px] font-semibold text-muted">{{ t('factory_erp.scan.trail') }}</h3>
                <ol class="mt-1 flex flex-wrap items-center gap-1.5 text-[12.5px]">
                    <li v-for="step in position.trail" :key="step.id" class="rounded-lg bg-subtle px-2 py-1">
                        {{ stageName(step.stage_id) }} · <span class="tabular text-ok">{{ formatNumber(step.good) }}</span><span v-if="step.rejects" class="tabular text-bad"> −{{ formatNumber(step.rejects) }}</span>
                    </li>
                </ol>
            </div>
            <div class="mt-4 flex flex-wrap gap-2">
                <template v-if="canMove && !found.voided && mode === 'find'">
                    <AppButton v-for="stage in position?.next ?? []" :key="stage.id" size="sm" variant="secondary" :icon="ArrowRight" :loading="busy" @click="sendNext(stage)">{{ t('factory_erp.scan.send_to', { stage: stage.name }) }}</AppButton>
                </template>
                <AppButton v-if="canMove && !found.voided" variant="ghost" size="sm" :icon="RotateCcw" @click="recutting = true">{{ t('factory_erp.recut.save') }}</AppButton>
            </div>
        </section>

        <section class="card mt-5">
            <header class="border-b border-line px-5 py-3">
                <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.scan.recent') }}</h2>
            </header>
            <EmptyState v-if="!recent.length" compact :icon="ScanLine" :title="t('factory_erp.scan.empty_title')" :text="t('factory_erp.scan.empty_text')" />
            <ul v-else class="divide-y divide-line">
                <li v-for="row in recent" :key="row.id" class="flex items-center gap-3 px-5 py-2.5 text-[13px]">
                    <span class="font-mono text-[12px]" dir="ltr">{{ row.code }}</span>
                    <span class="min-w-0 flex-1 truncate text-muted">{{ row.order_number }} · {{ variantLabel(row.variant_key) || '—' }}<span v-if="row.at"> · {{ row.at }}</span></span>
                    <span class="tabular font-medium">{{ row.quantity === null ? '' : formatNumber(row.quantity) }}</span>
                </li>
            </ul>
        </section>

        <RecutDialog v-if="found" :open="recutting" :order-id="found.order_id" :bundle="found" @close="recutting = false" @saved="recutSaved" />
    </PageFrame>
</template>
