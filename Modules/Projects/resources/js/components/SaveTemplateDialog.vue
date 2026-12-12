<script setup>
import { ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import TranslatedFields from '@/components/TranslatedFields.vue';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * "Save this project as a template" (PJ-4): a project template at the
 * company with this project's tasks and checklists, milestones (their
 * share of the total), team roles and length, all counted from its start.
 */
const props = defineProps({
    open: Boolean,
    project: { type: Object, default: null },
    calls: { type: Object, required: true },
});
const emit = defineEmits(['close', 'saved']);
const router = useRouter();

const name = ref({});
const errors = ref({});
const saving = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    name.value = { en: props.project?.service || props.project?.name || '' };
    errors.value = {};
});

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await props.calls.saveAsTemplate(props.project.id, name.value);
        toast.success(t('projects.save_template.saved', { name: data.name }), {
            action: { label: t('projects.save_template.open'), run: () => router.push({ name: 'projects-templates' }) },
        });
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
    <AppDialog :open="open" :title="t('projects.save_template.title')" :description="t('projects.save_template.text')" @close="emit('close')">
        <form id="save-template" novalidate @submit.prevent="save">
            <TranslatedFields v-model="name" :label="t('projects.templates.name')" :errors="errors" error-prefix="name" required :maxlength="120" autofocus />
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('projects.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="save-template" :loading="saving" :disabled="!name.en?.trim()">{{ t('projects.save_template.button') }}</AppButton>
        </template>
    </AppDialog>
</template>
