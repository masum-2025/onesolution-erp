<script setup>
import { computed, reactive, ref } from 'vue';
import { FileText, PenLine, Plus, Trash2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSwitch, EmptyState, ErrorState, PageFrame, SkeletonRows, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { onlineExamApi } from '../api';
import { useExamSetup } from '../setup';

/**
 * Instructions a student reads before a test starts ("Answer every
 * question; you have 30 minutes"). Who sets tests writes them; one that a
 * test uses is switched off instead of deleted.
 */
const api = onlineExamApi(currentOrganization().id);
const setup = useExamSetup();
const list = useResource(() => api.instructions());
const rows = computed(() => list.data.value?.data ?? []);
const mayWrite = computed(() => setup.can('write'));

const open = ref(false);
const editing = ref(null);
const form = reactive({ title: '', body: '', is_active: true });
const errors = ref({});
const busy = ref(false);

function edit(row = null) {
    editing.value = row;
    Object.assign(form, row ? { title: row.title, body: row.body, is_active: row.is_active } : { title: '', body: '', is_active: true });
    errors.value = {};
    open.value = true;
}

async function save() {
    busy.value = true;
    errors.value = {};
    const body = { title: form.title.trim(), body: form.body.trim(), is_active: form.is_active };
    try {
        if (editing.value) await api.updateInstruction(editing.value.id, { ...body, base_version: editing.value.version });
        else await api.createInstruction(body);
        toast.success(t('online_exam.instructions.saved'));
        open.value = false;
        list.reload();
        setup.reload();
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('online_exam.conflict'));
            open.value = false;
            list.reload();
            return;
        }
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

async function remove(row) {
    const yes = await confirmAction({ title: t('online_exam.instructions.delete_title'), message: t('online_exam.instructions.delete_text', { title: row.title }), confirmLabel: t('online_exam.actions.delete'), danger: true });
    if (!yes) return;
    try {
        await api.removeInstruction(row.id);
        toast.success(t('online_exam.instructions.deleted'));
        list.reload();
        setup.reload();
    } catch (error) {
        toast.error(error.message);
    }
}
</script>

<template>
    <PageFrame guide="online_exam.guide.instructions" :guide-settings="{ name: 'module-settings', params: { module: 'online_exam' } }" :title="t('online_exam.instructions.title')" :description="t('online_exam.instructions.text')">
        <template v-if="mayWrite" #actions>
            <AppButton variant="primary" :icon="Plus" @click="edit()">{{ t('online_exam.instructions.new') }}</AppButton>
        </template>

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="3" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="FileText" :title="t('online_exam.instructions.empty_title')" :text="t('online_exam.instructions.empty_text')">
                <AppButton v-if="mayWrite" variant="primary" :icon="Plus" @click="edit()">{{ t('online_exam.instructions.new') }}</AppButton>
            </EmptyState>
        </div>
        <div v-else class="space-y-3">
            <article v-for="row in rows" :key="row.id" class="card p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <h2 class="text-[15px] font-semibold text-fg">{{ row.title }}</h2>
                    <AppBadge :tone="row.is_active ? 'ok' : 'neutral'">{{ t(row.is_active ? 'online_exam.words.on' : 'online_exam.words.off') }}</AppBadge>
                </div>
                <p class="mt-2 whitespace-pre-line text-[13.5px] text-fg-2">{{ row.body }}</p>
                <div v-if="row.may_change" class="mt-3 flex flex-wrap gap-2">
                    <AppButton size="sm" :icon="PenLine" @click="edit(row)">{{ t('online_exam.actions.edit') }}</AppButton>
                    <AppButton size="sm" variant="danger-soft" :icon="Trash2" @click="remove(row)">{{ t('online_exam.actions.delete') }}</AppButton>
                </div>
            </article>
        </div>

        <AppDialog :open="open" :icon="FileText" :title="editing ? t('online_exam.instructions.edit_title') : t('online_exam.instructions.new')" @close="open = false">
            <form class="grid gap-4" @submit.prevent="save">
                <AppField v-slot="{ id }" :label="t('online_exam.fields.title')" :error="errors.title?.[0] ?? null">
                    <input :id="id" v-model="form.title" class="field-input" maxlength="150" required :placeholder="t('online_exam.instructions.title_hint')" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('online_exam.instructions.body')" :error="errors.body?.[0] ?? null">
                    <textarea :id="id" v-model="form.body" class="field-input min-h-32" maxlength="10000" required :placeholder="t('online_exam.instructions.body_hint')" />
                </AppField>
                <AppSwitch v-model="form.is_active" :label="t('online_exam.instructions.active')" show-label />
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="open = false">{{ t('core.actions.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="form.title.trim().length < 3 || form.body.trim().length < 3" @click="save">{{ t('core.actions.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
