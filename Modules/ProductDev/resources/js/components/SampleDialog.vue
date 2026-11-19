<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Shirt } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, CountInput, DateInput, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError } from '../lib';

/**
 * A sample asked for: the style (fixed when opened from a style), its kind,
 * the tech pack version it follows, pieces, a variant (some or all of the
 * style's attributes), the due date (empty = the rule's days) and who
 * makes it. Emits "saved" with the new sample.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    look: { type: Object, default: null },
    styleId: { type: String, default: '' },
});
const emit = defineEmits(['close', 'saved']);

const form = reactive({ style_id: '', sample_type_id: '', tech_pack_id: '', quantity: 1, variant: {}, due_on: '', owner_id: '', note: '' });
const errors = ref({});
const saving = ref(false);
const packs = ref([]);
let opId = newOpId();

const style = computed(() => (props.look?.styles ?? []).find((row) => row.id === form.style_id) ?? null);

watch(() => props.open, (open) => {
    if (!open) return;
    Object.assign(form, { style_id: props.styleId, sample_type_id: props.look?.sample_types?.[0]?.id ?? '', tech_pack_id: '', quantity: 1, variant: {}, due_on: '', owner_id: '', note: '' });
    errors.value = {};
    opId = newOpId();
});
watch(() => form.style_id, async (id) => {
    packs.value = [];
    form.tech_pack_id = '';
    form.variant = {};
    if (!id) return;
    try {
        packs.value = (await props.api.techPacks(id)).data.filter((pack) => pack.status !== 'superseded');
        form.tech_pack_id = packs.value.find((pack) => pack.status === 'released')?.id ?? '';
    } catch {
        packs.value = [];
    }
});

async function save() {
    const variant = Object.fromEntries(Object.entries(form.variant).filter(([, value]) => value));
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await props.api.createSample({
            style_id: form.style_id, sample_type_id: form.sample_type_id, tech_pack_id: form.tech_pack_id || null, quantity: form.quantity,
            variant, ...(form.due_on ? { due_on: form.due_on } : {}), owner_id: form.owner_id || null, note: form.note.trim() || null, op_id: opId,
        });
        toast.success(t('product_dev.common.saved'));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :title="t('product_dev.samples.new')" :description="t('product_dev.samples.dialog_text')" :icon="Shirt" @close="emit('close')">
        <form id="product-dev-sample" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('product_dev.fields.style')" :error="firstError(errors, 'style_id')" class="sm:col-span-2">
                <select :id="id" v-model="form.style_id" class="field-input" :disabled="!!styleId">
                    <option value="" disabled>{{ t('product_dev.common.choose_style') }}</option>
                    <option v-for="row in look?.styles ?? []" :key="row.id" :value="row.id">{{ row.code }} · {{ row.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('product_dev.fields.sample_type')" :error="firstError(errors, 'sample_type_id')">
                <select :id="id" v-model="form.sample_type_id" class="field-input">
                    <option v-for="type in look?.sample_types ?? []" :key="type.id" :value="type.id">{{ type.name }}</option>
                </select>
                <p v-if="look && !look.sample_types.length" class="mt-1 text-[12.5px] text-muted">{{ t('product_dev.samples.no_types') }}</p>
            </AppField>
            <AppField v-slot="{ id }" :label="t('product_dev.fields.tech_pack')" :error="firstError(errors, 'tech_pack_id')" optional>
                <select :id="id" v-model="form.tech_pack_id" class="field-input" :disabled="!packs.length">
                    <option value="">{{ t('product_dev.samples.no_tech_pack') }}</option>
                    <option v-for="pack in packs" :key="pack.id" :value="pack.id">{{ t('product_dev.tech_pack.version', { n: pack.version_no }) }} · {{ t(`product_dev.status.${pack.status}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('product_dev.fields.quantity')" :error="firstError(errors, 'quantity')">
                <CountInput :id="id" v-model="form.quantity" :min="1" class="field-input tabular" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('product_dev.fields.due_on')" :error="firstError(errors, 'due_on')" optional :hint="t('product_dev.samples.due_hint', { days: look?.sample_due_days ?? 7 })">
                <DateInput :id="id" v-model="form.due_on" />
            </AppField>
            <AppField v-for="axis in style?.variant_values ?? []" :key="axis.code" v-slot="{ id }" :label="axis.code" optional :error="firstError(errors, `variant.${axis.code}`, 'variant')">
                <select :id="id" v-model="form.variant[axis.code]" class="field-input">
                    <option value="">{{ t('product_dev.samples.any_value') }}</option>
                    <option v-for="value in axis.values" :key="value" :value="value">{{ value }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('product_dev.fields.owner')" :error="firstError(errors, 'owner_id')" optional>
                <select :id="id" v-model="form.owner_id" class="field-input">
                    <option value="">{{ t('product_dev.common.me') }}</option>
                    <option v-for="person in look?.people ?? []" :key="person.id" :value="person.id">{{ person.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('product_dev.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="2000" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('product_dev.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="product-dev-sample" :loading="saving" :disabled="!form.style_id || !form.sample_type_id">{{ t('product_dev.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
