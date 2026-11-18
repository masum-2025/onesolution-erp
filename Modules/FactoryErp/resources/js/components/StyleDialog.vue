<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Plus, Shirt } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import OwnFields from '@/components/OwnFields.vue';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { fieldToInput, fieldsToApi } from '../lib';
import BuyerPicker from './BuyerPicker.vue';

/**
 * Making or changing a style (product): buyer (CRM), number and name, kind
 * of product, what it varies by (an attribute set: Size and Colour, Wood
 * and Finish, or none) with its values in the order written (comma
 * between; the set's suggestions one tap away), the steps it goes through,
 * a note and the company's own fields. A value an order uses stays, and the
 * set changes only before any order has pieces; the server says so.
 */
const props = defineProps({ open: Boolean, style: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();

const form = reactive({ buyer_id: '', code: '', name: '', product_type: '', attribute_set_id: '', stage_template_id: '', values: {}, finished_item_id: '', note: '', extra: {} });
// Finished pieces go into the store as one of the company's Inventory items.
const finishedItems = computed(() => Object.values(setup.items.value).sort((a, b) => a.sku.localeCompare(b.sku)));
const errors = ref({});
const busy = ref(false);
const fields = computed(() => setup.fields('style'));
const list = (text) => [...new Set(String(text ?? '').split(/[,،\n]/).map((value) => value.trim()).filter(Boolean))];

// The chosen set's attributes; a style whose set is switched off keeps its own.
const attributes = computed(() => {
    const set = setup.attributeSets.value.find((item) => item.id === form.attribute_set_id);
    if (set) return set.attributes;
    if (props.style && form.attribute_set_id === (props.style.attribute_set_id ?? '')) {
        return (props.style.variant_values ?? []).map((axis) => ({ code: axis.code, name: axis.code, suggestions: [] }));
    }
    return [];
});
const offSet = computed(() => form.attribute_set_id && !setup.attributeSets.value.some((item) => item.id === form.attribute_set_id));
const buyerLabel = computed(() => setup.term('buyer', t('factory_erp.fields_.buyer')));

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    const style = props.style;
    Object.assign(form, {
        buyer_id: style?.buyer_id ?? '', code: style?.code ?? '', name: style?.name ?? '', product_type: style?.product_type ?? '',
        // A new style starts with the company's first set (most have one).
        attribute_set_id: style ? style.attribute_set_id ?? '' : setup.attributeSets.value[0]?.id ?? '',
        stage_template_id: style ? style.stage_template_id ?? '' : setup.stageTemplates.value[0]?.id ?? '',
        values: Object.fromEntries((style?.variant_values ?? []).map((axis) => [axis.code, axis.values.join(', ')])),
        note: style?.note ?? '', finished_item_id: style?.finished_item_id ?? '',
        extra: Object.fromEntries(fields.value.map((field) => [field.key, fieldToInput(field, style?.extra?.[field.key], setup.rules.value.order_currency)])),
    });
});
const addValue = (code, value) => {
    form.values = { ...form.values, [code]: [...list(form.values[code]), value].join(', ') };
};
const ready = computed(() => form.buyer_id && form.code.trim() && form.name.trim().length >= 2 && attributes.value.every((attribute) => list(form.values[attribute.code]).length));

async function save() {
    const { values, errors: fieldErrors } = fieldsToApi(fields.value, form.extra, setup.rules.value.order_currency);
    if (Object.keys(fieldErrors).length) {
        errors.value = Object.fromEntries(Object.keys(fieldErrors).map((key) => [`extra.${key}`, [t('factory_erp.fields.bad_value')]]));
        return;
    }
    busy.value = true;
    errors.value = {};
    const body = {
        buyer_id: form.buyer_id, code: form.code.trim(), name: form.name.trim(), product_type: form.product_type.trim() || null,
        attribute_set_id: form.attribute_set_id || null, stage_template_id: form.stage_template_id || null,
        variant_values: Object.fromEntries(attributes.value.map((attribute) => [attribute.code, list(form.values[attribute.code])])),
        finished_item_id: form.finished_item_id || null, note: form.note.trim() || null, extra: values,
    };
    try {
        const { data } = props.style ? await api.updateStyle(props.style.id, { ...body, base_version: props.style.version }) : await api.createStyle(body);
        toast.success(t('factory_erp.styles.saved'));
        emit('saved', data);
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            emit('conflict');
            return;
        }
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="Shirt" :title="style ? t('factory_erp.styles.edit') : t('factory_erp.styles.new')" :description="t('factory_erp.styles.dialog_text')" @close="emit('close')">
        <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="ready && save()">
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="buyerLabel" :error="errors.buyer_id?.[0] ?? null">
                <BuyerPicker :id="id" v-model="form.buyer_id" :can-add="setup.can('merchandise')" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.fields_.style_code')" :error="errors.code?.[0] ?? null">
                <input :id="id" v-model="form.code" class="field-input font-mono" dir="ltr" maxlength="40" placeholder="NW-2611" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.fields_.product_type')" optional>
                <input :id="id" v-model="form.product_type" class="field-input" maxlength="40" :placeholder="t('factory_erp.fields_.product_type_hint')" />
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.fields_.style_name')" :error="errors.name?.[0] ?? null">
                <input :id="id" v-model="form.name" class="field-input" maxlength="150" />
            </AppField>

            <AppField v-slot="{ id, describedby }" :label="t('factory_erp.fields_.attribute_set')" :hint="t('factory_erp.fields_.attribute_set_hint')" :error="errors.attribute_set_id?.[0] ?? null">
                <select :id="id" v-model="form.attribute_set_id" class="field-input" :aria-describedby="describedby">
                    <option value="">{{ t('factory_erp.fields_.no_variants') }}</option>
                    <option v-if="offSet" :value="form.attribute_set_id">{{ t('factory_erp.fields_.set_off') }}</option>
                    <option v-for="set in setup.attributeSets.value" :key="set.id" :value="set.id">{{ set.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.fields_.stage_template')" :error="errors.stage_template_id?.[0] ?? null" optional>
                <select :id="id" v-model="form.stage_template_id" class="field-input">
                    <option value="">{{ t('factory_erp.fields_.no_stages') }}</option>
                    <option v-for="template in setup.stageTemplates.value" :key="template.id" :value="template.id">{{ template.name }}</option>
                </select>
            </AppField>
            <p v-if="!setup.attributeSets.value.length" class="text-[12.5px] text-muted sm:col-span-2">
                {{ t('factory_erp.fields_.no_sets') }}
                <RouterLink v-if="setup.can('manage')" :to="{ name: 'fac-setup' }" class="font-medium text-brand underline">{{ t('factory_erp.product_setup.title') }}</RouterLink>
            </p>
            <AppField
                v-for="attribute in attributes"
                :key="attribute.code"
                v-slot="{ id, describedby }"
                class="sm:col-span-2"
                :label="attribute.name"
                :hint="t('factory_erp.fields_.list_hint')"
                :error="errors[`variant_values.${attribute.code}`]?.[0] ?? errors[`variant_values.${attribute.code}.0`]?.[0] ?? null"
            >
                <input :id="id" v-model="form.values[attribute.code]" class="field-input" :aria-describedby="describedby" :placeholder="attribute.suggestions.slice(0, 4).join(', ')" />
                <span v-if="attribute.suggestions.some((value) => !list(form.values[attribute.code]).includes(value))" class="mt-1.5 flex flex-wrap gap-1">
                    <AppButton
                        v-for="value in attribute.suggestions.filter((item) => !list(form.values[attribute.code]).includes(item))"
                        :key="value"
                        size="sm"
                        variant="ghost"
                        :icon="Plus"
                        :aria-label="t('factory_erp.fields_.add_value', { value, name: attribute.name })"
                        @click="addValue(attribute.code, value)"
                    >{{ value }}</AppButton>
                </span>
            </AppField>
            <p v-if="errors.variant_values?.[0]" class="text-[12.5px] text-bad sm:col-span-2" role="alert">{{ errors.variant_values[0] }}</p>

            <AppField v-slot="{ id, describedby }" class="sm:col-span-2" :label="t('factory_erp.fields_.finished_item')" :hint="t('factory_erp.fields_.finished_item_hint')" :error="errors.finished_item_id?.[0] ?? null" optional>
                <select :id="id" v-model="form.finished_item_id" class="field-input" :aria-describedby="describedby">
                    <option value="">{{ t('factory_erp.fields_.finished_item_none') }}</option>
                    <option v-for="item in finishedItems" :key="item.id" :value="item.id">{{ item.sku }} · {{ item.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.fields_.note')" optional>
                <textarea :id="id" v-model="form.note" class="field-input min-h-16" maxlength="2000" />
            </AppField>
            <div v-if="fields.length" class="sm:col-span-2">
                <OwnFields v-model="form.extra" :fields="fields" :errors="errors" :currency="setup.rules.value.order_currency" />
            </div>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('factory_erp.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
