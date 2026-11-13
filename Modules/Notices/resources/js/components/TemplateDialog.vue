<script setup>
import { reactive, ref, watch } from 'vue';
import { FileText } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import TranslatedFields from '@/components/TranslatedFields.vue';
import { cleanTexts, textsFor } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/** A template of notice wording: a name, a title and a body per language (fields such as {name} allowed). */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    template: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved', 'conflict']);

const form = reactive({ name: textsFor({}), title: textsFor({}), body: textsFor({}), is_active: true });
const errors = ref({});
const busy = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    form.name = textsFor(props.template?.name);
    form.title = textsFor(props.template?.title);
    form.body = textsFor(props.template?.body);
    form.is_active = props.template?.is_active ?? true;
});

async function save() {
    errors.value = {};
    busy.value = true;
    const body = { name: cleanTexts(form.name), title: cleanTexts(form.title), body: cleanTexts(form.body), is_active: form.is_active };
    try {
        if (props.template) body.base_version = props.template.version;
        await props.api.saveTemplate(body, props.template?.id ?? null);
        toast.success(t(props.template ? 'notices.templates.changed' : 'notices.templates.added'));
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('notices.conflict'));
            emit('conflict');
        } else {
            errors.value = error.errors ?? {};
            toast.error(error.message);
        }
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="FileText" :title="template ? t('notices.templates.edit_title') : t('notices.templates.new_title')" :description="t('notices.templates.dialog_text')" @close="emit('close')">
        <form class="space-y-4" novalidate @submit.prevent="save">
            <TranslatedFields v-model="form.name" :label="t('notices.templates.name')" required :errors="errors" error-prefix="name" :maxlength="80" />
            <TranslatedFields v-model="form.title" :label="t('notices.fields.title')" required :errors="errors" error-prefix="title" :maxlength="150" />
            <TranslatedFields v-model="form.body" :label="t('notices.fields.body')" required multiline :errors="errors" error-prefix="body" :maxlength="2000" />
            <AppSwitch v-model="form.is_active" :label="t('notices.templates.active')" show-label />
            <button type="submit" class="sr-only" tabindex="-1">{{ t('core.actions.save') }}</button>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" @click="save">{{ t('core.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
