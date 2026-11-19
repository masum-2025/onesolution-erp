<script setup>
import { computed, ref, watch } from 'vue';
import { LayoutGrid } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../../api';
import { useFactorySetup } from '../../setup';
import { bpToPercent, milliToText, percentToBp, piecesOf, quantityToMilli, sheetToRatios } from '../../lib';
import VariantSheet from '../VariantSheet.vue';

/**
 * A marker (cutting layout) of an order: code, the material from the bill
 * of materials, length and width in that material's unit, efficiency, and
 * pieces of each variant per ply typed on the variant sheet. Once a lay
 * was cut on it only the note can change (the server refuses the rest).
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    order: { type: Object, required: true },
    style: { type: Object, required: true },
    marker: { type: Object, default: null },
    materials: { type: Array, default: () => [] }, // the order's BOM items (requirements rows)
});
const emit = defineEmits(['close', 'saved']);
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const axes = computed(() => props.style.variant_values ?? []);
const names = computed(() => setup.attributeNames(props.style.attribute_set_id));
const locked = computed(() => props.marker?.used === true);

const form = ref({});
const sheet = ref({});
const busy = ref(false);
watch(() => props.open, (open) => {
    if (!open) return;
    const marker = props.marker;
    form.value = {
        code: marker?.code ?? '',
        item_id: marker?.item_id ?? (props.materials[0]?.item_id ?? ''),
        length: marker ? milliToText(marker.length_milli) : '',
        width: marker?.width_milli ? milliToText(marker.width_milli) : '',
        efficiency: marker?.efficiency_bp ? bpToPercent(marker.efficiency_bp) : '',
        note: marker?.note ?? '',
    };
    sheet.value = Object.fromEntries((marker?.ratios ?? []).map((row) => [row.variant_key, String(row.ratio)]));
});

const unit = computed(() => setup.unitCode(form.value.item_id));
const lengthMilli = computed(() => quantityToMilli(form.value.length));
const widthBad = computed(() => form.value.width !== '' && quantityToMilli(form.value.width) === null);
const efficiencyBp = computed(() => (form.value.efficiency === '' ? null : percentToBp(form.value.efficiency)));
const efficiencyBad = computed(() => form.value.efficiency !== '' && (efficiencyBp.value === null || efficiencyBp.value < 1 || efficiencyBp.value > 10000));
const ratios = computed(() => sheetToRatios(sheet.value, axes.value));
const perPly = computed(() => ratios.value.reduce((sum, row) => sum + row.ratio, 0));
const sheetBad = computed(() => Object.values(sheet.value).some((text) => piecesOf(text) === null));
const lowEfficiency = computed(() => efficiencyBp.value !== null && efficiencyBp.value < (setup.rules.value.marker_efficiency_warn_bp ?? 0));
const ready = computed(() => locked.value || (lengthMilli.value !== null && !widthBad.value && !efficiencyBad.value && !sheetBad.value && perPly.value > 0));

async function save() {
    busy.value = true;
    const note = form.value.note.trim() || null;
    const body = locked.value ? { note } : {
        ...(form.value.code.trim() ? { code: form.value.code.trim() } : {}),
        item_id: form.value.item_id || null,
        length_milli: lengthMilli.value,
        width_milli: form.value.width === '' ? null : quantityToMilli(form.value.width),
        efficiency_bp: efficiencyBp.value,
        ratios: ratios.value,
        note,
    };
    try {
        const saved = props.marker
            ? await api.updateMarker(props.order.id, props.marker.id, { ...body, base_version: props.marker.version })
            : await api.createMarker(props.order.id, body);
        toast.success(t('factory_erp.markers.saved', { code: saved.data.code }));
        emit('saved', saved.data);
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('factory_erp.conflict') : error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="LayoutGrid" size="lg" :title="marker ? t('factory_erp.markers.edit_title', { code: marker.code }) : t('factory_erp.markers.new_title', { number: order.number })" :description="locked ? t('factory_erp.markers.locked') : t('factory_erp.markers.dialog_text')" @close="emit('close')">
        <div class="grid gap-3 sm:grid-cols-2">
            <AppField v-slot="{ id }" :label="t('factory_erp.markers.code')" :hint="t('factory_erp.markers.code_hint')">
                <input :id="id" v-model="form.code" class="field-input" maxlength="30" dir="ltr" :disabled="locked" placeholder="M1" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.markers.material')">
                <select :id="id" v-model="form.item_id" class="field-input" :disabled="locked">
                    <option value="">{{ t('factory_erp.markers.no_material') }}</option>
                    <option v-for="row in materials" :key="row.item_id" :value="row.item_id">{{ row.sku }} · {{ row.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.markers.length', { unit })" :error="form.length !== '' && lengthMilli === null ? t('factory_erp.markers.number_bad') : ''">
                <input :id="id" v-model="form.length" class="field-input tabular" inputmode="decimal" :disabled="locked" placeholder="4.25" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.markers.width', { unit })" :error="widthBad ? t('factory_erp.markers.number_bad') : ''">
                <input :id="id" v-model="form.width" class="field-input tabular" inputmode="decimal" :disabled="locked" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.markers.efficiency')" :error="efficiencyBad ? t('factory_erp.markers.efficiency_bad') : ''" :hint="lowEfficiency ? t('factory_erp.markers.low_hint', { percent: formatNumber((setup.rules.value.marker_efficiency_warn_bp ?? 0) / 100) }) : ''">
                <input :id="id" v-model="form.efficiency" class="field-input tabular" inputmode="decimal" :disabled="locked" placeholder="82.5" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.issues.note')">
                <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
            </AppField>
        </div>
        <p class="mt-4 text-[13px] font-medium text-fg">{{ t('factory_erp.markers.ratios') }}</p>
        <p class="text-[12px] text-muted">{{ t('factory_erp.markers.ratios_text') }}</p>
        <div class="mt-2 rounded-xl border border-line p-2" :class="locked ? 'pointer-events-none opacity-70' : ''">
            <VariantSheet v-model="sheet" :axes="axes" :names="names" />
        </div>
        <p class="mt-2 text-[12.5px] text-muted">{{ t('factory_erp.markers.per_ply', { pieces: formatNumber(perPly) }) }}</p>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('factory_erp.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.markers.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
