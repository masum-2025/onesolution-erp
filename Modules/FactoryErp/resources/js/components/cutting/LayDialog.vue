<script setup>
import { computed, ref, watch } from 'vue';
import { Plus, Scissors, Trash2 } from 'lucide-vue-next';
import { DateInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import { currentOrganization } from '@/lib/session';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../../api';
import { useFactorySetup } from '../../setup';
import { cutAllowed, formatMilli, linesToApi, markerPieces, piecesOf, plannedMilli, quantityToMilli, rollTotals, sheetToLines, variantLabel } from '../../lib';
import VariantSheet from '../VariantSheet.vue';

/**
 * A new lay: from a marker (pick it, type the plies: the pieces are its
 * ratios × plies; the rolls spread, which must add up to the plies) or by
 * pieces typed on the variant sheet. Either way at most what is left plus
 * the allowance; bundles are tied by the server when it is saved (bundle
 * size from the rules unless typed). One op_id per opening, so a double tap
 * saves once.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    order: { type: Object, required: true },
    style: { type: Object, required: true },
    markers: { type: Array, default: () => [] }, // active markers of the order
    cut: { type: Object, default: () => ({}) },
    ordered: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'saved']);
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const axes = computed(() => props.style.variant_values ?? []);
const names = computed(() => setup.attributeNames(props.style.attribute_set_id));
const allowanceBp = computed(() => setup.rules.value.over_cut_bp ?? 0);
const label = (key) => variantLabel(key) || t('factory_erp.sheet.pieces');

const mode = ref('marker');
const markerId = ref('');
const plies = ref('');
const rolls = ref([]);
const used = ref('');
const tableNo = ref('');
const bundleSize = ref('');
const sheet = ref({});
const cutOn = ref('');
const note = ref('');
const busy = ref(false);
let opId = '';
const emptyRoll = () => ({ roll_no: '', shade: '', width: '', used: '', plies: '', end_bit: '' });
const rollFields = ['roll_no', 'shade', 'plies', 'used', 'width', 'end_bit'];
const rollLabel = (key) => (key === 'used' ? t('factory_erp.lay.used', { unit: unit.value }) : t(`factory_erp.lay.${key}`));
watch(() => props.open, (open) => {
    if (!open) return;
    mode.value = props.markers.length ? 'marker' : 'pieces';
    markerId.value = props.markers[0]?.id ?? '';
    plies.value = '';
    rolls.value = [];
    used.value = '';
    tableNo.value = '';
    bundleSize.value = '';
    sheet.value = {};
    cutOn.value = setup.data.value?.today ?? '';
    note.value = '';
    opId = newOpId();
});

const marker = computed(() => props.markers.find((row) => row.id === markerId.value) ?? null);
const unit = computed(() => (marker.value?.item_id ? setup.unitCode(marker.value.item_id) : ''));
const pliesCount = computed(() => piecesOf(plies.value));
const totals = computed(() => rollTotals(rolls.value));
const rollBad = computed(() => rolls.value.some((roll) => piecesOf(roll.plies) === null || piecesOf(roll.plies) < 1 || quantityToMilli(roll.used) === null
    || (roll.width !== '' && quantityToMilli(roll.width) === null) || (roll.end_bit !== '' && quantityToMilli(roll.end_bit) === null)));
const pliesMismatch = computed(() => rolls.value.length > 0 && totals.value.plies !== (pliesCount.value ?? 0));

// Rolls that failed incoming inspection: a warning, or no lay where the company blocks them (the server checks again).
const failedRolls = ref({ bad: [], mode: 'warn' });
let rollTimer = null;
watch(() => [marker.value?.item_id, rolls.value.map((roll) => roll.roll_no.trim()).filter(Boolean).join(',')], ([itemId, numbers]) => {
    clearTimeout(rollTimer);
    if (!itemId || !numbers) {
        failedRolls.value = { bad: [], mode: 'warn' };
        return;
    }
    rollTimer = setTimeout(async () => {
        try {
            failedRolls.value = (await api.rollCheck(itemId, numbers.split(','))).data;
        } catch {
            failedRolls.value = { bad: [], mode: 'warn' };
        }
    }, 400);
});
const rollsBlocked = computed(() => failedRolls.value.mode === 'block' && failedRolls.value.bad.length > 0);
const planned = computed(() => plannedMilli(pliesCount.value ?? 0, marker.value?.length_milli ?? 0, setup.rules.value.lay_end_allowance_bp ?? 0));

// Pieces per variant key, either way.
const cells = computed(() => (mode.value === 'marker'
    ? markerPieces(marker.value?.ratios ?? [], pliesCount.value ?? 0)
    : Object.fromEntries(sheetToLines(sheet.value, axes.value).filter((line) => line.quantity > 0).map((line) => [line.key, line.quantity]))));
const pieces = computed(() => Object.values(cells.value).reduce((sum, value) => sum + value, 0));
const tooMany = computed(() => Object.entries(cells.value).filter(([key, quantity]) => quantity > cutAllowed(props.ordered[key] ?? 0, allowanceBp.value) - (props.cut[key] ?? 0)).map(([key]) => key));
const sheetBad = computed(() => mode.value === 'pieces' && Object.values(sheet.value).some((text) => piecesOf(text) === null));
const sizeBad = computed(() => bundleSize.value !== '' && !(piecesOf(bundleSize.value) >= 1));
const usedBad = computed(() => used.value !== '' && quantityToMilli(used.value) === null);
const ready = computed(() => cutOn.value && pieces.value > 0 && !tooMany.value.length && !sheetBad.value && !sizeBad.value
    && (mode.value === 'pieces' || (marker.value && pliesCount.value > 0 && !rollBad.value && !pliesMismatch.value && !usedBad.value && !rollsBlocked.value)));

async function save() {
    busy.value = true;
    const common = {
        cut_on: cutOn.value,
        ...(note.value.trim() ? { note: note.value.trim() } : {}),
        ...(tableNo.value.trim() ? { table_no: tableNo.value.trim() } : {}),
        ...(bundleSize.value !== '' ? { bundle_size: piecesOf(bundleSize.value) } : {}),
        op_id: opId,
    };
    const body = mode.value === 'pieces'
        ? { ...common, lines: linesToApi(sheetToLines(sheet.value, axes.value)) }
        : {
            ...common,
            marker_id: markerId.value,
            plies: pliesCount.value,
            ...(rolls.value.length
                ? { rolls: rolls.value.map((roll) => ({
                    ...(roll.roll_no.trim() ? { roll_no: roll.roll_no.trim() } : {}),
                    ...(roll.shade.trim() ? { shade: roll.shade.trim() } : {}),
                    ...(roll.width !== '' ? { width_milli: quantityToMilli(roll.width) } : {}),
                    used_milli: quantityToMilli(roll.used),
                    plies: piecesOf(roll.plies),
                    ...(roll.end_bit !== '' ? { end_bit_milli: quantityToMilli(roll.end_bit) } : {}),
                })) }
                : (used.value !== '' ? { used_milli: quantityToMilli(used.value) } : {})),
        };
    try {
        const made = await api.cut(props.order.id, body);
        toast.success(t('factory_erp.lay.saved', { lay: formatNumber(made.data.lay_number), bundles: formatNumber(made.data.bundles ?? 0) }));
        emit('saved', made.data);
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="Scissors" size="lg" :title="t('factory_erp.cutting.new_title', { number: order.number })" :description="t('factory_erp.lay.text', { percent: formatNumber(allowanceBp / 100) })" @close="emit('close')">
        <AppSegmented v-model="mode" size="sm" class="mb-3" :label="t('factory_erp.lay.mode')"
            :options="[{ value: 'marker', label: t('factory_erp.lay.by_marker') }, { value: 'pieces', label: t('factory_erp.lay.by_pieces') }]" />

        <div class="grid gap-3 sm:grid-cols-3">
            <AppField v-slot="{ id }" :label="t('factory_erp.cutting.day')">
                <DateInput :id="id" v-model="cutOn" :max="setup.data.value?.today" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.lay.table')" optional>
                <input :id="id" v-model="tableNo" class="field-input" maxlength="20" placeholder="T-1" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.lay.bundle_size')" :hint="t('factory_erp.lay.bundle_size_hint', { size: formatNumber(setup.rules.value.bundle_size ?? 0) })" :error="sizeBad ? t('factory_erp.lay.whole_number') : ''" optional>
                <input :id="id" v-model="bundleSize" class="field-input tabular" inputmode="numeric" :placeholder="String(setup.rules.value.bundle_size ?? '')" />
            </AppField>
        </div>

        <template v-if="mode === 'marker'">
            <p v-if="!markers.length" class="mt-3 rounded-xl bg-subtle p-3 text-[13px] text-muted">{{ t('factory_erp.lay.no_markers') }}</p>
            <div v-else class="mt-3 grid gap-3 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('factory_erp.lay.marker')">
                    <select :id="id" v-model="markerId" class="field-input">
                        <option v-for="row in markers" :key="row.id" :value="row.id">{{ row.code }} · {{ t('factory_erp.markers.per_ply', { pieces: formatNumber(row.pieces_per_ply) }) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.lay.plies')" :error="plies !== '' && !(pliesCount > 0) ? t('factory_erp.lay.whole_number') : ''">
                    <input :id="id" v-model="plies" class="field-input tabular" inputmode="numeric" placeholder="60" />
                </AppField>
            </div>
            <p v-if="marker && pliesCount > 0" class="mt-2 text-[12.5px] text-muted">
                {{ Object.entries(cells).map(([key, quantity]) => `${label(key)} ${formatNumber(quantity)}`).join(' · ') }}
                <template v-if="planned"> · {{ t('factory_erp.lay.planned', { quantity: formatMilli(planned), unit }) }}</template>
            </p>

            <div v-if="markers.length" class="mt-4">
                <div class="flex items-center gap-2">
                    <p class="flex-1 text-[13px] font-medium text-fg">{{ t('factory_erp.lay.rolls') }}</p>
                    <AppButton size="sm" variant="ghost" :icon="Plus" @click="rolls.push(emptyRoll())">{{ t('factory_erp.lay.add_roll') }}</AppButton>
                </div>
                <p v-if="!rolls.length" class="text-[12px] text-muted">{{ t('factory_erp.lay.rolls_text') }}</p>
                <!-- Column names once on a wide screen; on a phone each box carries its own small label. -->
                <div v-if="rolls.length" class="mt-2 hidden grid-cols-[repeat(6,minmax(0,1fr))_2.25rem] gap-2 px-2 text-[11.5px] font-medium text-muted sm:grid">
                    <span v-for="key in rollFields" :key="key">{{ rollLabel(key) }}</span>
                </div>
                <div v-for="(roll, index) in rolls" :key="index" class="mt-1.5 grid grid-cols-2 gap-2 rounded-xl border border-line p-2 sm:grid-cols-[repeat(6,minmax(0,1fr))_2.25rem]">
                    <label v-for="key in rollFields" :key="key" class="block">
                        <span class="mb-0.5 block text-[11.5px] text-muted sm:sr-only">{{ rollLabel(key) }}</span>
                        <input v-model="roll[key]" class="field-input" :class="key === 'roll_no' || key === 'shade' ? '' : 'tabular'" :maxlength="key === 'roll_no' ? 40 : 20"
                            :inputmode="key === 'plies' ? 'numeric' : key === 'roll_no' || key === 'shade' ? 'text' : 'decimal'" />
                    </label>
                    <AppButton size="sm" variant="ghost" class="self-end" :icon="Trash2" :aria-label="t('factory_erp.lay.remove_roll')" @click="rolls.splice(index, 1)" />
                </div>
                <p v-if="rolls.length" class="mt-2 text-[12.5px]" :class="pliesMismatch || rollBad ? 'text-bad' : 'text-muted'" :role="pliesMismatch ? 'alert' : undefined">
                    {{ rollBad ? t('factory_erp.lay.roll_bad') : t('factory_erp.lay.roll_totals', { plies: formatNumber(totals.plies), of: formatNumber(pliesCount ?? 0), used: formatMilli(totals.used_milli), unit }) }}
                </p>
                <p v-if="failedRolls.bad.length" class="mt-2 text-[12.5px]" :class="rollsBlocked ? 'text-bad' : 'text-warn-fg'" role="alert">
                    {{ t(rollsBlocked ? 'factory_erp.lay.failed_rolls_block' : 'factory_erp.lay.failed_rolls_warn', { rolls: failedRolls.bad.join(', ') }) }}
                </p>
                <AppField v-else v-slot="{ id }" class="mt-2" :label="t('factory_erp.lay.used', { unit })" :error="usedBad ? t('factory_erp.markers.number_bad') : ''" optional>
                    <input :id="id" v-model="used" class="field-input tabular sm:w-48" inputmode="decimal" />
                </AppField>
            </div>
        </template>

        <div v-else class="mt-3 rounded-xl border border-line p-2">
            <VariantSheet v-model="sheet" :axes="axes" :names="names" />
        </div>

        <p v-if="tooMany.length" class="mt-2 text-[12.5px] text-bad" role="alert">
            {{ t('factory_erp.cutting.too_many', { cells: tooMany.map(label).join(', ') }) }}
        </p>
        <AppField v-slot="{ id }" class="mt-3" :label="t('factory_erp.issues.note')">
            <input :id="id" v-model="note" class="field-input" maxlength="300" :placeholder="t('factory_erp.cutting.note_hint')" />
        </AppField>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('factory_erp.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.cutting.save', { pieces: formatNumber(pieces) }) }}</AppButton>
        </template>
    </AppDialog>
</template>
