<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Plus, Route, Trash2 } from 'lucide-vue-next';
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
 * Making or changing a stage template: code, name, and its stages in order.
 * Each stage says which of today's steps reports into it (cutting, sewing,
 * into the store, packing, shipping; each at most once) and whether QC
 * checks there.
 */
const COUNTS = ['cut', 'sew', 'receive', 'pack', 'ship'];
const props = defineProps({ open: Boolean, template: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = factoryApi(currentOrganization().id);

const form = reactive({ code: '', name: {}, stages: [], is_active: true });
const errors = ref({});
const busy = ref(false);
const codeOf = (text) => String(text ?? '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/^[^a-z]+/, '').slice(0, 20);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    Object.assign(form, {
        code: props.template?.code ?? '', name: { ...(props.template?.names ?? {}) }, is_active: props.template?.is_active ?? true,
        stages: (props.template?.stages ?? []).map((stage) => ({ code: stage.code, name: { ...stage.names }, counts_as: stage.counts_as ?? '', is_qc_point: stage.is_qc_point })),
    });
    if (!form.stages.length) add();
});
function add() {
    form.stages.push({ code: '', name: {}, counts_as: '', is_qc_point: false });
}
const move = (index, by) => {
    const [item] = form.stages.splice(index, 1);
    form.stages.splice(index + by, 0, item);
};
// A step already reporting into another stage is not offered again.
const taken = (index) => form.stages.filter((stage, other) => other !== index).map((stage) => stage.counts_as).filter(Boolean);
const ready = computed(() => form.code.trim() && (form.name.en ?? '').trim().length >= 2 && form.stages.length > 0
    && form.stages.every((stage) => (stage.code || codeOf(stage.name.en)) && (stage.name.en ?? '').trim().length >= 2));

async function save() {
    busy.value = true;
    errors.value = {};
    const texts = (value) => Object.fromEntries(Object.entries(value).map(([locale, text]) => [locale, (text ?? '').trim() || null]));
    const body = {
        code: form.code.trim(), name: texts(form.name),
        stages: form.stages.map((stage) => ({ code: stage.code || codeOf(stage.name.en), name: texts(stage.name), counts_as: stage.counts_as || null, is_qc_point: stage.is_qc_point })),
    };
    try {
        const { data } = props.template ? await api.updateStageTemplate(props.template.id, { ...body, is_active: form.is_active, base_version: props.template.version }) : await api.createStageTemplate(body);
        toast.success(t('factory_erp.product_setup.template_saved'));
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
    <AppDialog :open="open" size="lg" :icon="Route" :title="template ? t('factory_erp.product_setup.template_edit') : t('factory_erp.product_setup.template_new')" :description="t('factory_erp.product_setup.template_text')" @close="emit('close')">
        <form class="grid gap-4" @submit.prevent="ready && save()">
            <AppField v-slot="{ id }" :label="t('factory_erp.defects.code')" :error="errors.code?.[0] ?? null">
                <input :id="id" v-model="form.code" class="field-input font-mono uppercase sm:w-48" dir="ltr" maxlength="30" placeholder="GARMENT" />
            </AppField>
            <TranslatedFields v-model="form.name" :label="t('factory_erp.defects.name')" :errors="errors" required :maxlength="80" />

            <fieldset class="space-y-3">
                <legend class="text-[13px] font-semibold text-fg">{{ t('factory_erp.product_setup.stages') }}</legend>
                <p v-if="errors.stages?.[0]" class="text-[12.5px] text-bad" role="alert">{{ errors.stages[0] }}</p>
                <ol class="space-y-3">
                    <li v-for="(stage, index) in form.stages" :key="index" class="space-y-3 rounded-xl border border-line p-3">
                        <div class="flex items-center gap-2">
                            <span class="tabular grid size-7 place-items-center rounded-lg bg-subtle text-[12px] font-bold">{{ index + 1 }}</span>
                            <span class="min-w-0 flex-1 truncate text-[13px] font-medium">{{ stage.name.en || t('factory_erp.product_setup.stage') }}</span>
                            <AppButton size="sm" variant="ghost" :disabled="index === 0" :aria-label="t('factory_erp.product_setup.move_up')" @click="move(index, -1)">↑</AppButton>
                            <AppButton size="sm" variant="ghost" :disabled="index === form.stages.length - 1" :aria-label="t('factory_erp.product_setup.move_down')" @click="move(index, 1)">↓</AppButton>
                            <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :disabled="form.stages.length === 1" :aria-label="t('factory_erp.product_setup.remove')" @click="form.stages.splice(index, 1)" />
                        </div>
                        <TranslatedFields v-model="stage.name" :label="t('factory_erp.product_setup.stage_name')" :errors="errors" :error-prefix="`stages.${index}.name`" required :maxlength="60" />
                        <div class="grid gap-3 sm:grid-cols-[10rem_1fr_auto] sm:items-end">
                            <AppField v-slot="{ id }" :label="t('factory_erp.product_setup.attribute_code')" :error="errors[`stages.${index}.code`]?.[0] ?? null">
                                <input :id="id" v-model="stage.code" class="field-input font-mono" dir="ltr" maxlength="20" :placeholder="codeOf(stage.name.en) || 'sew'" />
                            </AppField>
                            <AppField v-slot="{ id, describedby }" :label="t('factory_erp.product_setup.counts_as')" :hint="t('factory_erp.product_setup.counts_as_hint')" :error="errors[`stages.${index}.counts_as`]?.[0] ?? null" optional>
                                <select :id="id" v-model="stage.counts_as" class="field-input" :aria-describedby="describedby">
                                    <option value="">{{ t('factory_erp.product_setup.counts_none') }}</option>
                                    <option v-for="step in COUNTS" :key="step" :value="step" :disabled="taken(index).includes(step)">{{ t(`factory_erp.product_setup.counts.${step}`) }}</option>
                                </select>
                            </AppField>
                            <AppSwitch v-model="stage.is_qc_point" :label="t('factory_erp.product_setup.qc_point')" show-label class="pb-2" />
                        </div>
                    </li>
                </ol>
                <AppButton size="sm" :icon="Plus" @click="add">{{ t('factory_erp.product_setup.add_stage') }}</AppButton>
            </fieldset>

            <div v-if="template">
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
