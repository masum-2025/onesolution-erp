<script setup>
import { computed, ref, watch } from 'vue';
import { Eye, EyeOff, FileImage, FileSpreadsheet, FileText, Paperclip, PenLine, Presentation, Trash2, Upload } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import { appUrl } from '@/lib/basePath';
import { newOpId } from '@/lib/billing';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { fileSize } from '../lib';

/**
 * Files on a project or one of its tasks (PJ-5). Everyone who sees the
 * project opens them (through a short signed link the server makes each
 * time); who runs the tasks adds, renames, shares with the client and
 * removes; a task's people add to their task and change their own. The
 * server says what each person may do (`can`); the file type and size are
 * checked there too. With `taskId` only that task's files, in a smaller
 * layout for the task panel.
 */
const props = defineProps({
    projectId: { type: String, required: true },
    calls: { type: Object, required: true },
    taskId: { type: String, default: null },
});
const emit = defineEmits(['count']);

const ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx,.pptx';
const ICONS = { pdf: FileText, docx: FileText, xlsx: FileSpreadsheet, pptx: Presentation, jpg: FileImage, png: FileImage, webp: FileImage };

const items = ref([]);
const can = ref({ add: false, share: false });
const state = ref('loading'); // loading | ready | error
const busy = ref(null); // what is being done: 'upload', or `open-${id}` …
const share = ref(false); // share the next upload with the client
const fileError = ref('');
const renaming = ref(null); // { id, title }
const picker = ref(null);
const compact = computed(() => !!props.taskId);

async function load() {
    try {
        const result = await props.calls.files(props.projectId, props.taskId);
        items.value = result.data;
        can.value = result.meta.can;
        state.value = 'ready';
        emit('count', items.value.length);
    } catch {
        state.value = 'error';
    }
}
watch(() => [props.projectId, props.taskId], load, { immediate: true });

async function run(key, call) {
    if (busy.value) return null;
    busy.value = key;
    try {
        return await call();
    } catch (failure) {
        if (['version_conflict', 'file_not_found', 'project_closed'].includes(failure.code)) await load();
        return failure;
    } finally {
        busy.value = null;
    }
}

async function upload(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    fileError.value = '';
    const result = await run('upload', () => props.calls.uploadFile(props.projectId, file, { task_id: props.taskId, shared_with_client: share.value, op_id: newOpId() }));
    if (result instanceof Error) {
        fileError.value = result.errors?.file?.[0] ?? '';
        if (!fileError.value) toast.error(result.message);
        return;
    }
    toast.success(t('projects.files.added', { title: result.data.title }));
    share.value = false;
    await load();
}

async function open(item) {
    const result = await run(`open-${item.id}`, () => props.calls.fileLink(props.projectId, item.id));
    if (result instanceof Error) return toast.error(result.message);
    if (result) window.open(appUrl(result.data.url), '_blank', 'noopener');
}

async function toggleShare(item) {
    const result = await run(`share-${item.id}`, () => props.calls.changeFile(props.projectId, item.id, { shared_with_client: !item.shared_with_client, base_version: item.version }));
    if (result instanceof Error) return toast.error(result.message);
    toast.success(t(result.data.shared_with_client ? 'projects.files.shared_toast' : 'projects.files.unshared_toast', { title: item.title }));
    await load();
}

async function rename(item) {
    const title = renaming.value.title.trim();
    if (!title || title === item.title) {
        renaming.value = null;
        return;
    }
    const result = await run(`rename-${item.id}`, () => props.calls.changeFile(props.projectId, item.id, { title, base_version: item.version }));
    if (result instanceof Error) return toast.error(result.errors?.title?.[0] ?? result.message);
    renaming.value = null;
    await load();
}

async function remove(item) {
    const answer = await confirmAction({
        title: t('projects.files.remove_title', { title: item.title }),
        message: t('projects.files.remove_text'),
        confirmLabel: t('projects.files.remove'),
        danger: true,
    });
    if (!answer) return;
    const result = await run(`remove-${item.id}`, () => props.calls.removeFile(props.projectId, item.id, item.version));
    if (result instanceof Error) return toast.error(result.message);
    toast.success(t('projects.files.removed', { title: item.title }));
    await load();
}

function size(bytes) {
    const shown = fileSize(bytes);

    return t(`projects.files.${shown.unit}`, { size: formatNumber(shown.size) });
}
</script>

<template>
    <section :class="compact ? '' : 'card mb-5 px-5 py-4'" :aria-label="t('projects.files.title')">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <component :is="compact ? 'h3' : 'h2'" :class="compact ? 'text-[13px] font-semibold text-fg-2' : 'text-[14.5px] font-semibold'">
                {{ t('projects.files.title') }}
                <span v-if="items.length" class="tabular ms-1 text-[12.5px] font-normal text-muted">{{ formatNumber(items.length) }}</span>
            </component>
            <div v-if="can.add && state === 'ready'" class="flex flex-wrap items-center gap-3">
                <label v-if="can.share" class="flex items-center gap-1.5 text-[12.5px] text-muted">
                    <input v-model="share" type="checkbox" class="size-4" />
                    {{ t('projects.files.share_next') }}
                </label>
                <input ref="picker" type="file" class="sr-only" :accept="ACCEPT" :aria-label="t('projects.files.add')" @change="upload" />
                <AppButton size="sm" variant="secondary" :icon="Upload" :loading="busy === 'upload'" :disabled="!!busy" @click="picker?.click()">{{ t('projects.files.add') }}</AppButton>
            </div>
        </div>
        <p v-if="can.add && state === 'ready'" class="mb-2 text-[12px] text-muted">{{ t('projects.files.types') }}</p>
        <p v-if="fileError" class="mb-2 text-[12.5px] text-bad" role="alert">{{ fileError }}</p>

        <p v-if="state === 'loading'" class="text-[13px] text-muted">{{ t('projects.files.loading') }}</p>
        <p v-else-if="state === 'error'" class="text-[13px] text-bad">
            {{ t('projects.files.error') }}
            <button type="button" class="ms-1 underline" @click="load">{{ t('projects.team.retry') }}</button>
        </p>
        <p v-else-if="!items.length" class="text-[13px] text-muted">{{ t(can.add ? (compact ? 'projects.files.empty_task' : 'projects.files.empty') : 'projects.files.empty_read') }}</p>
        <ul v-else class="space-y-1.5">
            <li v-for="item in items" :key="item.id" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-xl border border-line px-3 py-2">
                <component :is="ICONS[item.type] ?? Paperclip" class="size-4 shrink-0 text-muted" aria-hidden="true" />
                <div class="min-w-0 flex-1">
                    <form v-if="renaming?.id === item.id" class="flex gap-1.5" @submit.prevent="rename(item)">
                        <input v-model="renaming.title" class="field-input py-1 text-[13px]" maxlength="150" :aria-label="t('projects.files.name')" @keydown.esc="renaming = null" />
                        <AppButton type="submit" size="sm" variant="primary" :loading="busy === `rename-${item.id}`">{{ t('projects.common.save') }}</AppButton>
                    </form>
                    <button v-else type="button" class="block max-w-full truncate text-start text-[13.5px] font-medium text-brand hover:underline" dir="auto"
                        :disabled="busy === `open-${item.id}`" :title="t('projects.files.open')" @click="open(item)">{{ item.title }}</button>
                    <p class="text-[12px] text-muted">
                        {{ [item.type?.toUpperCase(), size(item.size_bytes), item.uploaded_by?.name, formatDate(item.created_at)].filter(Boolean).join(' · ') }}
                    </p>
                </div>
                <AppBadge v-if="item.shared_with_client" tone="brand">{{ t('projects.files.shared') }}</AppBadge>
                <span class="flex gap-1">
                    <AppButton v-if="item.can.share" size="icon" variant="ghost" :icon="item.shared_with_client ? EyeOff : Eye" :disabled="!!busy"
                        :aria-label="t(item.shared_with_client ? 'projects.files.unshare_name' : 'projects.files.share_name', { title: item.title })"
                        :title="t(item.shared_with_client ? 'projects.files.unshare' : 'projects.files.share')" @click="toggleShare(item)" />
                    <AppButton v-if="item.can.edit" size="icon" variant="ghost" :icon="PenLine" :disabled="!!busy" :aria-label="t('projects.files.rename_name', { title: item.title })"
                        @click="renaming = { id: item.id, title: item.title }" />
                    <AppButton v-if="item.can.remove" size="icon" variant="ghost" :icon="Trash2" :disabled="!!busy" :aria-label="t('projects.files.remove_name', { title: item.title })" @click="remove(item)" />
                </span>
            </li>
        </ul>
    </section>
</template>
