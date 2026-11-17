<script setup>
import { computed, ref, watch } from 'vue';
import { Award } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSwitch, TranslatedFields, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { recognitionApi } from '../api';
import { fieldErrors } from '../lib';

/** Add or change a kind of award: a short code, its name and a line about it per language, on or off. */
const props = defineProps({ open: Boolean, type: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = recognitionApi(currentOrganization().id);
const editing = computed(() => !!props.type);
const form = ref({ code: '', name: {}, description: {}, is_active: true });
const errors = ref({});
const saving = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    form.value = props.type
        ? { code: props.type.code, name: { ...props.type.name }, description: { ...(props.type.description ?? {}) }, is_active: props.type.is_active }
        : { code: '', name: {}, description: {}, is_active: true };
});
const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    errors.value = {};
    saving.value = true;
    try {
        const body = { code: form.value.code.trim(), name: form.value.name, description: form.value.description, is_active: form.value.is_active };
        if (editing.value) await api.updateType(props.type.id, { ...body, base_version: props.type.version });
        else await api.createType(body);
        toast.success(t('recognition.types.saved'));
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('recognition.conflict'));
            emit('conflict');
            return;
        }
        errors.value = fieldErrors(error) ?? {};
        if (!fieldErrors(error)) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="Award" :title="t(editing ? 'recognition.types.edit_title' : 'recognition.types.new')" :description="t('recognition.types.dialog_text')" @close="emit('close')">
        <form id="recognition-type" class="space-y-4" @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('recognition.fields.code')" :hint="t('recognition.fields.code_hint')" :error="err('code')">
                <input :id="id" v-model="form.code" class="field-input uppercase" maxlength="20" pattern="[A-Za-z0-9_\-]+" required dir="ltr" />
            </AppField>
            <TranslatedFields v-model="form.name" :label="t('recognition.fields.type_name')" required :maxlength="100" :errors="errors" error-prefix="name" />
            <TranslatedFields v-model="form.description" :label="t('recognition.fields.type_text')" multiline :maxlength="300" :errors="errors" error-prefix="description" />
            <AppSwitch v-model="form.is_active" :label="t('recognition.types.in_use')" show-label />
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('recognition.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="recognition-type" variant="primary" :loading="saving">{{ t('recognition.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
