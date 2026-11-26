<script setup>
import { computed, ref, watch } from 'vue';
import { FileText, Trash2, Upload } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { api } from '@/lib/http';
import { appUrl } from '@/lib/basePath';
import { confirmAction } from '@/lib/dialogs';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * Papers on one record of a generated module (the attachments block): listed,
 * opened through a short-lived signed link, added (PDF or image; the server
 * checks type and size) and removed by managers, unless the record is locked.
 */
const props = defineProps({
    open: Boolean,
    title: { type: String, default: '' },
    base: { type: String, required: true },
    record: { type: Object, default: null },
    canManage: Boolean,
    locked: Boolean,
});
const emit = defineEmits(['close']);
const url = computed(() => `${props.base}/${props.record?.id}/files`);
const state = ref({ loading: true, error: null, items: [] });
const busy = ref('');
const fileError = ref('');
const input = ref(null);

async function load() {
    state.value = { ...state.value, loading: true, error: null };
    try {
        state.value = { loading: false, error: null, items: (await api(url.value)).data };
    } catch (error) {
        state.value = { loading: false, error, items: [] };
    }
}
watch(() => props.open, (open) => {
    if (!open || !props.record) return;
    fileError.value = '';
    load();
});

async function add(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    const body = new FormData();
    body.append('file', file);
    busy.value = 'add';
    fileError.value = '';
    try {
        await api(url.value, { method: 'POST', body });
        toast.success(t('generated.file_added'));
        load();
    } catch (error) {
        fileError.value = error.errors?.file?.[0] ?? '';
        if (!fileError.value) toast.error(error.message);
    } finally {
        busy.value = '';
    }
}
async function openFile(file) {
    busy.value = `open-${file.id}`;
    try {
        const { data } = await api(`${url.value}/${file.id}/link`);
        window.open(appUrl(data.url), '_blank', 'noopener');
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = '';
    }
}
async function remove(file) {
    const yes = await confirmAction({ title: t('generated.remove_title', { name: file.title }), message: t('generated.file_remove_text'), confirmLabel: t('generated.remove'), danger: true });
    if (!yes) return;
    try {
        await api(`${url.value}/${file.id}`, { method: 'DELETE' });
        toast.success(t('generated.removed'));
        load();
    } catch (error) {
        toast.error(error.message);
    }
}
const kb = (bytes) => formatNumber(Math.max(1, Math.round(bytes / 1024)));
</script>

<template>
    <AppDialog :open="open" size="md" :title="t('generated.files_of', { name: title })" @close="emit('close')">
        <SkeletonRows v-if="state.loading" :rows="3" />
        <ErrorState v-else-if="state.error" :error="state.error" @retry="load()" />
        <EmptyState v-else-if="!state.items.length" :icon="FileText" :title="t('generated.no_files')" />
        <ul v-else class="divide-y divide-line">
            <li v-for="file in state.items" :key="file.id" class="flex items-center gap-2 py-2">
                <FileText class="size-4 shrink-0 text-muted" aria-hidden="true" />
                <button type="button" class="min-w-0 flex-1 truncate text-start text-[13.5px] text-brand hover:underline" :disabled="busy === `open-${file.id}`" @click="openFile(file)">
                    {{ file.title }}
                </button>
                <span class="tabular shrink-0 text-[12px] text-muted">{{ kb(file.size_bytes) }} KB</span>
                <AppButton v-if="canManage && !locked" size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('generated.remove')" @click="remove(file)" />
            </li>
        </ul>
        <p v-if="locked" class="mt-3 text-[13px] text-muted">{{ t('generated.files_locked') }}</p>
        <p v-if="fileError" class="mt-3 text-[13px] text-bad" role="alert">{{ fileError }}</p>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('generated.close') }}</AppButton>
            <template v-if="canManage && !locked">
                <input ref="input" type="file" class="sr-only" accept="application/pdf,image/jpeg,image/png,image/webp" @change="add" />
                <AppButton variant="primary" :icon="Upload" :loading="busy === 'add'" @click="input?.click()">{{ t('generated.add_file') }}</AppButton>
            </template>
        </template>
    </AppDialog>
</template>
