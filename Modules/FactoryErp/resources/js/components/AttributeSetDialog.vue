<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Plus, Tags, Trash2 } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import TranslatedFields from '@/components/TranslatedFields.vue';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';

/**
 * Making or changing an attribute set: code, name in each language, and at
 * most three attributes in order (a short code, a name, values to offer).
 * Products already made keep their own values, so changing a set is safe.
 */
const MAX = 3;
const props = defineProps({ open: Boolean, set: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = factoryApi(currentOrganization().id);

const form = reactive({ code: '', name: {}, attributes: [], is_active: true });
const errors = ref({});
const busy = ref(false);
const list = (text) => [...new Set(String(text ?? '').split(/[,،\n]/).map((value) => value.trim()).filter(Boolean))];
// A code from the English name: "Pack size" -> "pack_size".
const codeOf = (text) => String(text ?? '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/^[^a-z]+/, '').slice(0, 20);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    Object.assign(form, {
        code: props.set?.code ?? '', name: { ...(props.set?.names ?? {}) }, is_active: props.set?.is_active ?? true,
        attributes: (props.set?.attributes ?? []).map((attribute) => ({ code: attribute.code, name: { ...attribute.names }, suggestions: attribute.suggestions.join(', '), fixed: true })),
    });
});
const add = () => form.attributes.push({ code: '', name: {}, suggestions: '', fixed: false });
const move = (index, by) => {
    const [item] = form.attributes.splice(index, 1);
    form.attributes.splice(index + by, 0, item);
};
const ready = computed(() => form.code.trim() && (form.name.en ?? '').trim().length >= 2
    && form.attributes.every((attribute) => (attribute.code || codeOf(attribute.name.en)) && (attribute.name.en ?? '').trim()));

async function save() {
    busy.value = true;
    errors.value = {};
    const texts = (value) => Object.fromEntries(Object.entries(value).map(([locale, text]) => [locale, (text ?? '').trim() || null]));
    const body = {
        code: form.code.trim(), name: texts(form.name),
        attributes: form.attributes.map((attribute) => ({ code: attribute.code || codeOf(attribute.name.en), name: texts(attribute.name), suggestions: list(attribute.suggestions) })),
    };
    try {
        const { data } = props.set ? await api.updateAttributeSet(props.set.id, { ...body, is_active: form.is_active, base_version: props.set.version }) : await api.createAttributeSet(body);
        toast.success(t('factory_erp.product_setup.set_saved'));
        emit('saved', data);
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            emit('saved', null);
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
    <AppDialog :open="open" size="lg" :icon="Tags" :title="set ? t('factory_erp.product_setup.set_edit') : t('factory_erp.product_setup.set_new')" :description="t('factory_erp.product_setup.set_text')" @close="emit('close')">
        <form class="grid gap-4" @submit.prevent="ready && save()">
            <AppField v-slot="{ id }" :label="t('factory_erp.defects.code')" :error="errors.code?.[0] ?? null">
                <input :id="id" v-model="form.code" class="field-input font-mono uppercase sm:w-48" dir="ltr" maxlength="30" placeholder="GARMENT" />
            </AppField>
            <TranslatedFields v-model="form.name" :label="t('factory_erp.defects.name')" :errors="errors" required :maxlength="80" />

            <fieldset class="space-y-3">
                <legend class="text-[13px] font-semibold text-fg">{{ t('factory_erp.product_setup.attributes') }}</legend>
                <p class="text-[12px] text-muted">{{ t('factory_erp.product_setup.attributes_hint', { max: MAX }) }}</p>
                <p v-if="errors.attributes?.[0]" class="text-[12.5px] text-bad" role="alert">{{ errors.attributes[0] }}</p>
                <div v-for="(attribute, index) in form.attributes" :key="index" class="space-y-3 rounded-xl border border-line p-3">
                    <div class="flex items-center gap-2">
                        <span class="tabular grid size-7 place-items-center rounded-lg bg-subtle text-[12px] font-bold">{{ index + 1 }}</span>
                        <span class="min-w-0 flex-1 truncate text-[13px] font-medium">{{ attribute.name.en || t('factory_erp.product_setup.attribute') }}</span>
                        <AppButton size="sm" variant="ghost" :disabled="index === 0" :aria-label="t('factory_erp.product_setup.move_up')" @click="move(index, -1)">↑</AppButton>
                        <AppButton size="sm" variant="ghost" :disabled="index === form.attributes.length - 1" :aria-label="t('factory_erp.product_setup.move_down')" @click="move(index, 1)">↓</AppButton>
                        <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('factory_erp.product_setup.remove')" @click="form.attributes.splice(index, 1)" />
                    </div>
                    <TranslatedFields v-model="attribute.name" :label="t('factory_erp.product_setup.attribute_name')" :errors="errors" :error-prefix="`attributes.${index}.name`" required :maxlength="40" />
                    <div class="grid gap-3 sm:grid-cols-[10rem_1fr]">
                        <AppField v-slot="{ id }" :label="t('factory_erp.product_setup.attribute_code')" :error="errors[`attributes.${index}.code`]?.[0] ?? null">
                            <input :id="id" v-model="attribute.code" class="field-input font-mono" dir="ltr" maxlength="20" :readonly="attribute.fixed" :placeholder="codeOf(attribute.name.en) || 'size'" />
                        </AppField>
                        <AppField v-slot="{ id, describedby }" :label="t('factory_erp.product_setup.suggestions')" :hint="t('factory_erp.fields_.list_hint')" :error="errors[`attributes.${index}.suggestions.0`]?.[0] ?? null" optional>
                            <input :id="id" v-model="attribute.suggestions" class="field-input" :aria-describedby="describedby" placeholder="S, M, L, XL" />
                        </AppField>
                    </div>
                </div>
                <AppButton v-if="form.attributes.length < MAX" size="sm" :icon="Plus" @click="add">{{ t('factory_erp.product_setup.add_attribute') }}</AppButton>
                <p v-if="!form.attributes.length" class="text-[12px] text-muted">{{ t('factory_erp.product_setup.no_attributes') }}</p>
            </fieldset>

            <div v-if="set">
                <AppSwitch v-model="form.is_active" :label="t('factory_erp.lines.in_use')" show-label />
                <p class="mt-1 text-[12px] text-muted">{{ t('factory_erp.product_setup.off_hint') }}</p>
            </div>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('factory_erp.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
